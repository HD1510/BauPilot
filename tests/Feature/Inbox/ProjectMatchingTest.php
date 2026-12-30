<?php

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Enums\ProjectStatus;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\Project;
use App\Support\Inbox\CategorizedMail;
use App\Support\Inbox\MailCategorizer;
use App\Support\Inbox\ProjectDirectory;
use App\Support\Tenancy\CompanyContext;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    config([
        'services.microsoft.client_id' => 'client-id',
        'services.microsoft.client_secret' => 'client-secret',
        'services.microsoft.tenant' => 'mandant-id',
        'services.anthropic.key' => null,
    ]);
});

afterEach(function () {
    app(CompanyContext::class)->clear();
});

/**
 * Zwei Kunden: Huber mit einem laufenden Projekt, die Wohnbau mit zwei
 * laufenden und einem abgeschlossenen.
 *
 * @return array<string, Customer|Project>
 */
function projectFixtures(Company $company): array
{
    app(CompanyContext::class)->set($company);

    $huber = Customer::factory()->create(['company_id' => $company->id, 'name' => 'Huber Maria', 'email' => 'maria.huber@example.com']);
    $wohnbau = Customer::factory()->create(['company_id' => $company->id, 'name' => 'Wohnbau Steyr GmbH', 'email' => 'office@wohnbau.example', 'vat_id' => 'ATU1']);
    $project = fn (Customer $customer, string $title, ?string $address, ProjectStatus $status = ProjectStatus::Active): Project => Project::factory()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'title' => $title,
        'site_address' => $address,
        'status' => $status,
    ]);

    return [
        'huber' => $huber,
        'wohnbau' => $wohnbau,
        'bad' => $project($huber, 'Badsanierung Huber', "Hauptstraße 12\n4020 Linz"),
        'tiefgarage' => $project($wohnbau, 'Tiefgarage Abdichtung', 'Bahnhofstr. 7a, 4400 Steyr', ProjectStatus::Open),
        'stiege' => $project($wohnbau, 'Stiege 3 Sanierung', '4400 Steyr, Wehrgrabengasse 21'),
        'alt' => $project($wohnbau, 'Dachsanierung Altbau', 'Kirchengasse 3, 4400 Steyr', ProjectStatus::Done),
    ];
}

test('projekte werden an baustellenadresse und titel im text erkannt', function (string $subject, string $text, ?string $expected) {
    $company = Company::factory()->create();
    $fixtures = projectFixtures($company);

    $match = ProjectDirectory::load()->inText($subject, $text);

    expect($match?->id)->toBe($expected === null ? null : $fixtures[$expected]->id);

    if ($match !== null) {
        expect($match->source)->toBe('text');
    }
})->with([
    'straße und hausnummer' => ['Termin', 'Wir kommen morgen in die Hauptstraße 12.', 'bad'],
    'abgekürzt geschrieben' => ['Lieferung Hauptstr. 12', '', 'bad'],
    'ausgeschrieben statt abgekürzt' => ['Baustelle Bahnhofstraße 7a', '', 'tiefgarage'],
    'adresse mit plz zuerst' => ['', 'Gerüst für die Wehrgrabengasse 21 ist bestellt.', 'stiege'],
    'andere hausnummer' => ['Hauptstraße 120', 'und Hauptstraße 1', null],
    'hausnummer mit anderem zusatz' => ['Bahnhofstraße 7', '', null],
    'ganzer titel' => ['AW: Badsanierung Huber – Fliesen', '', 'bad'],
    'titel im text, schreibweise egal' => ['Frage', 'zur TIEFGARAGE-ABDICHTUNG noch etwas', 'tiefgarage'],
    'nur ein wort des titels reicht nicht' => ['Badsanierung', 'Wir sanieren gerade unser Bad.', null],
    'abgeschlossene projekte zählen nicht' => ['Kirchengasse 3', 'Dachsanierung Altbau', null],
    'nichts erkennbar' => ['Guten Tag', 'Schöne Grüße', null],
]);

test('über den kunden wird nur ein eindeutiges laufendes projekt vermutet', function () {
    $company = Company::factory()->create();
    $f = projectFixtures($company);
    $directory = ProjectDirectory::load();

    // Ein einziges laufendes Projekt → dieses.
    expect($directory->forCustomer($f['huber']->id, 'Kurze Frage', 'Wann geht es weiter?', MailCategory::Customer)?->id)->toBe($f['bad']->id)
        ->and($directory->forCustomer($f['huber']->id, 'Kurze Frage', '', MailCategory::Customer)?->source)->toBe('customer')
        // Eine neue Anfrage gehört nicht automatisch zum laufenden Projekt.
        ->and($directory->forCustomer($f['huber']->id, 'Anfrage Carport', '', MailCategory::Inquiry))->toBeNull()
        // Mehrere Projekte: das, zu dem die Wörter passen …
        ->and($directory->forCustomer($f['wohnbau']->id, 'Tiefgarage: Termin', '', MailCategory::Appointment)?->id)->toBe($f['tiefgarage']->id)
        ->and($directory->forCustomer($f['wohnbau']->id, 'Frage', 'zur Stiege im dritten Stock', MailCategory::Customer)?->id)->toBe($f['stiege']->id)
        // … sonst keines (beide in Steyr, kein weiteres Wort).
        ->and($directory->forCustomer($f['wohnbau']->id, 'Rechnung', 'Baustelle in Steyr', MailCategory::Invoice))->toBeNull()
        ->and($directory->forCustomer($f['wohnbau']->id, 'Allgemeines', '', MailCategory::Customer))->toBeNull()
        ->and($directory->forCustomer(null, 'Tiefgarage', '', MailCategory::Customer))->toBeNull();
});

test('ein projekt am eigenen firmensitz wird nicht an der adresse erkannt', function () {
    $company = Company::factory()->create(['address' => 'Industriestraße 5, 4020 Linz']);
    app(CompanyContext::class)->set($company);
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    Project::factory()->create(['company_id' => $company->id, 'customer_id' => $customer->id, 'title' => 'Lagerhalle Umbau', 'site_address' => 'Industriestr. 5, 4020 Linz', 'status' => ProjectStatus::Active]);

    $directory = ProjectDirectory::load();

    // Die Adresse steht in jeder zitierten Signatur der eigenen Firma.
    expect($directory->inText('AW: Angebot', 'Bau GmbH, Industriestraße 5, 4020 Linz'))->toBeNull()
        ->and($directory->inText('Lagerhalle Umbau', ''))->not->toBeNull();
});

test('beim abruf werden e-mails dem projekt zugeordnet und antworten folgen dem verlauf', function () {
    [, $company] = actingMember();
    $f = projectFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();

    $from = fn (string $name, string $address): array => ['emailAddress' => ['name' => $name, 'address' => $address]];
    fakeMicrosoft([
        // Lieferant schreibt zur Baustelle – Adresse im Text.
        graphMail(['subject' => 'Lieferavis', 'bodyPreview' => 'Fenster kommen.', 'body' => ['contentType' => 'text', 'content' => 'Die Fenster kommen am Dienstag zur Wehrgrabengasse 21.'], 'from' => $from('Fenster Hofer', 'dispo@hofer.example'), 'conversationId' => 'verlauf-fenster']),
        // Antwort im selben Verlauf, ohne Adresse.
        graphMail(['subject' => 'AW: Lieferavis', 'bodyPreview' => 'Doch erst Mittwoch.', 'body' => ['contentType' => 'text', 'content' => 'Doch erst Mittwoch.'], 'from' => $from('Fenster Hofer', 'dispo@hofer.example'), 'conversationId' => 'verlauf-fenster']),
        // Kundin mit einem einzigen laufenden Projekt.
        graphMail(['subject' => 'Wand versetzen?', 'bodyPreview' => 'Geht das noch?', 'body' => ['contentType' => 'text', 'content' => 'Geht das noch?'], 'from' => $from('Maria Huber', 'maria.huber@example.com'), 'conversationId' => 'verlauf-huber']),
        // Neue Anfrage derselben Kundin → kein Projekt.
        graphMail(['subject' => 'Anfrage Carport', 'bodyPreview' => 'Bitte um Angebot.', 'body' => ['contentType' => 'text', 'content' => 'Bitte um Angebot.'], 'from' => $from('Maria Huber', 'maria.huber@example.com'), 'conversationId' => 'verlauf-carport']),
        graphMail(['subject' => 'Newsletter', 'bodyPreview' => 'Hier abmelden.', 'body' => ['contentType' => 'text', 'content' => 'Hier abmelden.'], 'from' => $from('Shop', 'news@shop.example')]),
    ]);

    $this->post('/inbox/sync')->assertSessionHas('success', '5 neue E-Mails abgerufen.');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored['Lieferavis']->project_id)->toBe($f['stiege']->id)
        ->and($stored['Lieferavis']->project_source)->toBe('text')
        ->and($stored['Lieferavis']->conversation_key)->toBe(sha1('verlauf-fenster'))
        ->and($stored['AW: Lieferavis']->project_id)->toBe($f['stiege']->id)
        ->and($stored['AW: Lieferavis']->project_source)->toBe('thread')
        ->and($stored['Wand versetzen?']->project_id)->toBe($f['bad']->id)
        ->and($stored['Wand versetzen?']->project_source)->toBe('customer')
        ->and($stored['Anfrage Carport']->project_id)->toBeNull()
        ->and($stored['Newsletter']->project_id)->toBeNull()
        ->and($stored['Newsletter']->conversation_key)->toBeNull();

    app(CompanyContext::class)->clear();

    $this->get('/start')->assertInertia(fn ($page) => $page
        ->where('messages', fn ($messages) => collect($messages)->firstWhere('subject', 'Lieferavis')['project'] == ['id' => $f['stiege']->id, 'title' => 'Stiege 3 Sanierung']
            && collect($messages)->firstWhere('subject', 'AW: Lieferavis')['project_source'] === 'thread'
            && collect($messages)->firstWhere('subject', 'Anfrage Carport')['project'] === null)
        ->reloadOnly('partners', fn ($reload) => $reload
            // 4 Projekte (laufende zuerst) + 2 Kunden.
            ->has('partners', 6)
            ->where('partners.0.kind', 'project')
            ->where('partners.0.name', 'Badsanierung Huber')
            ->where('partners.0.detail', 'Huber Maria')
            ->where('partners.0.customer_id', $f['huber']->id)
            ->where('partners.3.name', 'Dachsanierung Altbau')
            ->where('partners.3.detail', 'Wohnbau Steyr GmbH · abgeschlossen')));
});

test('die ki wählt aus den laufenden projekten und ersetzt nur vermutungen', function () {
    [, $company] = actingMember();
    $f = projectFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();

    $from = fn (string $name, string $address): array => ['emailAddress' => ['name' => $name, 'address' => $address]];
    $body = fn (string $text): array => ['contentType' => 'text', 'content' => $text];
    fakeMicrosoft([
        graphMail(['subject' => 'Sicher erkannt', 'body' => $body('Baustelle Hauptstraße 12'), 'from' => $from('Fremd', 'a@fremd.example')]),
        graphMail(['subject' => 'Nur vermutet', 'body' => $body('Geht das noch?'), 'from' => $from('Maria Huber', 'maria.huber@example.com')]),
        graphMail(['subject' => 'Von der KI erkannt', 'body' => $body('Wegen der Garage unten.'), 'from' => $from('Fremd', 'b@fremd.example')]),
        graphMail(['subject' => 'Erfundene Nummer', 'body' => $body('Irgendwas.'), 'from' => $from('Fremd', 'c@fremd.example')]),
    ]);

    $offered = [];
    test()->mock(MailCategorizer::class, function ($mock) use (&$offered, $f) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldReceive('categorize')->andReturnUsing(function (array $mails, array $projects) use (&$offered, $f): array {
            $offered = $projects;

            return collect($mails)->map(fn (array $mail): CategorizedMail => new CategorizedMail(
                MailCategory::Customer,
                'Kurz.',
                false,
                projectId: match ($mail['subject']) {
                    // Die KI widerspricht – sicher Erkanntes bleibt trotzdem.
                    'Sicher erkannt' => $f['tiefgarage']->id,
                    // Vermutung wird durch „kein Projekt" ersetzt.
                    'Nur vermutet' => null,
                    'Von der KI erkannt' => $f['tiefgarage']->id,
                    default => null,
                },
            ))->all();
        });
    });

    $this->post('/inbox/sync')->assertSessionHas('success');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    // Nur laufende Projekte gehen an die KI, mit Kunde und Baustelle.
    expect(array_keys($offered))->toEqualCanonicalizing([$f['bad']->id, $f['tiefgarage']->id, $f['stiege']->id])
        ->and($offered[$f['bad']->id])->toBe(['title' => 'Badsanierung Huber', 'customer' => 'Huber Maria', 'address' => 'Hauptstraße 12 4020 Linz'])
        ->and($stored['Sicher erkannt']->project_id)->toBe($f['bad']->id)
        ->and($stored['Sicher erkannt']->project_source)->toBe('text')
        ->and($stored['Nur vermutet']->project_id)->toBeNull()
        ->and($stored['Nur vermutet']->project_source)->toBeNull()
        ->and($stored['Von der KI erkannt']->project_id)->toBe($f['tiefgarage']->id)
        ->and($stored['Von der KI erkannt']->project_source)->toBe('ai')
        ->and($stored['Erfundene Nummer']->project_id)->toBeNull();
});

test('projekt von hand zuordnen: der verlauf folgt, lösen nimmt ihn wieder mit', function () {
    [, $company] = actingMember();
    $f = projectFixtures($company);
    $make = fn (array $attributes): InboxMessage => InboxMessage::factory()->create(['company_id' => $company->id, 'conversation_key' => sha1('verlauf'), ...$attributes]);
    $message = $make(['subject' => 'Diese']);
    $reply = $make(['subject' => 'Antwort im Verlauf']);
    $guessed = $make(['subject' => 'Bisher vermutet', 'project_id' => $f['bad']->id, 'project_source' => 'customer']);
    $other = $make(['subject' => 'Anderer Verlauf', 'conversation_key' => sha1('anders')]);
    app(CompanyContext::class)->clear();

    $this->patch("/inbox/{$message->id}", ['project' => $f['stiege']->id])
        ->assertSessionHas('success', 'Dem Projekt „Stiege 3 Sanierung“ zugeordnet. 2 weitere E-Mails aus demselben Verlauf wurden mit zugeordnet.');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->project_id)->toBe($f['stiege']->id)
        ->and($message->project_source)->toBe('manual')
        ->and($reply->refresh()->project_id)->toBe($f['stiege']->id)
        ->and($reply->project_source)->toBe('thread')
        ->and($guessed->refresh()->project_id)->toBe($f['stiege']->id)
        ->and($other->refresh()->project_id)->toBeNull();

    // Eine spätere Antwort im Verlauf kommt von selbst dazu.
    Mailbox::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();
    fakeMicrosoft([graphMail(['subject' => 'AW: Diese', 'conversationId' => 'verlauf', 'from' => ['emailAddress' => ['name' => 'Fremd', 'address' => 'x@fremd.example']]])]);
    $this->post('/inbox/sync')->assertSessionHas('success', '1 neue E-Mail abgerufen.');

    app(CompanyContext::class)->set($company);
    $late = InboxMessage::query()->where('subject', 'AW: Diese')->sole();

    expect($late->project_id)->toBe($f['stiege']->id)
        ->and($late->project_source)->toBe('thread');

    app(CompanyContext::class)->clear();
    $this->patch("/inbox/{$message->id}", ['project' => null])->assertSessionHas('success', 'Projekt-Zuordnung gelöst.');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->project_id)->toBeNull()
        ->and($reply->refresh()->project_id)->toBeNull()
        ->and($late->refresh()->project_id)->toBeNull();
});

test('zuordnen zu fremden oder unbekannten projekten wird abgelehnt', function () {
    [, $company] = actingMember();
    $message = InboxMessage::factory()->create(['company_id' => $company->id]);
    $otherCompany = Company::factory()->create();
    $foreign = Project::factory()->create(['company_id' => $otherCompany->id, 'customer_id' => Customer::factory()->create(['company_id' => $otherCompany->id])->id]);

    $this->patch("/inbox/{$message->id}", ['project' => $foreign->id])->assertSessionHasErrors('project');
    $this->patch("/inbox/{$message->id}", ['project' => 'abc'])->assertSessionHasErrors('project');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->project_id)->toBeNull();
});

test('die projektseite zeigt die zugeordneten e-mails – der baustelle nicht', function () {
    [$user, $company] = actingMember();
    $f = projectFixtures($company);
    InboxMessage::factory()->create(['company_id' => $company->id, 'project_id' => $f['bad']->id, 'subject' => 'Zum Bad', 'from_name' => 'Maria Huber', 'summary' => 'Kurzfassung']);
    InboxMessage::factory()->create(['company_id' => $company->id, 'project_id' => $f['stiege']->id, 'subject' => 'Zur Stiege']);
    app(CompanyContext::class)->clear();

    $this->get("/projects/{$f['bad']->id}")->assertInertia(fn ($page) => $page
        ->has('mails', 1)
        ->where('mails.0.subject', 'Zum Bad')
        ->where('mails.0.from', 'Maria Huber')
        ->where('mails.0.summary', 'Kurzfassung'));

    $company->users()->updateExistingPivot($user->id, ['role' => CompanyRole::Site->value]);

    $this->get("/projects/{$f['bad']->id}")->assertInertia(fn ($page) => $page->where('mails', null));
});

test('einem projekt zugeordnete e-mails bleiben über die 30 tage hinaus', function () {
    [, $company] = actingMember();
    $f = projectFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Alt, ohne Projekt', 'received_at' => now()->subDays(40)]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Alt, beim Projekt', 'received_at' => now()->subDays(40), 'project_id' => $f['bad']->id, 'project_source' => 'manual']);
    app(CompanyContext::class)->clear();
    fakeMicrosoft();

    $this->post('/inbox/sync')->assertSessionHas('success');

    app(CompanyContext::class)->set($company);

    expect(InboxMessage::query()->pluck('subject')->all())->toBe(['Alt, beim Projekt']);
});
