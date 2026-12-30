<?php

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Support\Inbox\CategorizedMail;
use App\Support\Inbox\IncomingMail;
use App\Support\Inbox\MailCategorizer;
use App\Support\Inbox\RuleCategorizer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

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
 * @param  Closure(array<int, mixed>): array<int, CategorizedMail>  $answer
 */
function fakeCategorizer(Closure $answer): void
{
    test()->mock(MailCategorizer::class, function ($mock) use ($answer) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldReceive('categorize')->andReturnUsing($answer);
    });
}

test('abruf speichert neue e-mails, sortiert nach stichwörtern und erkennt kunden', function () {
    [, $company] = actingMember();
    app(CompanyContext::class)->set($company);
    $mailbox = Mailbox::factory()->create(['company_id' => $company->id]);
    $huber = Customer::factory()->create(['company_id' => $company->id, 'email' => 'maria.huber@example.com']);
    $gruber = Customer::factory()->create(['company_id' => $company->id, 'email' => null]);
    CustomerContact::factory()->create(['company_id' => $company->id, 'customer_id' => $gruber->id, 'email' => 'Bauleitung@gruber.at']);
    app(CompanyContext::class)->clear();

    $mails = [
        graphMail(),
        graphMail([
            'subject' => 'Rechnung 2026-118',
            'bodyPreview' => 'Anbei unsere Rechnung.',
            'from' => ['emailAddress' => ['name' => 'Baustoffe Berger', 'address' => 'rechnung@berger.at']],
            'hasAttachments' => true,
        ]),
        graphMail([
            'subject' => 'Unsere Winteraktion',
            'bodyPreview' => 'Jetzt sparen. Hier vom Newsletter abmelden.',
            'from' => ['emailAddress' => ['name' => 'Werkzeug-Shop', 'address' => 'news@shop.example']],
        ]),
        graphMail([
            'subject' => 'Wand im Erdgeschoß',
            'bodyPreview' => 'Können wir die Wand doch versetzen?',
            'from' => ['emailAddress' => ['name' => 'Bauleitung Gruber', 'address' => 'bauleitung@gruber.at']],
        ]),
    ];
    fakeMicrosoft($mails);

    $this->from('/start')->post('/inbox/sync')
        ->assertRedirect('/start')
        ->assertSessionHas('success', '4 neue E-Mails abgerufen.');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored)->toHaveCount(4)
        ->and($stored['Anfrage Badsanierung']->category)->toBe(MailCategory::Inquiry)
        ->and($stored['Anfrage Badsanierung']->needs_action)->toBeTrue()
        ->and($stored['Anfrage Badsanierung']->customer_id)->toBe($huber->id)
        ->and($stored['Anfrage Badsanierung']->from_email)->toBe('maria.huber@example.com')
        ->and($stored['Anfrage Badsanierung']->web_link)->toBe('https://outlook.office365.com/owa/?ItemID=abc')
        ->and($stored['Rechnung 2026-118']->category)->toBe(MailCategory::Invoice)
        ->and($stored['Rechnung 2026-118']->has_attachments)->toBeTrue()
        ->and($stored['Unsere Winteraktion']->category)->toBe(MailCategory::Advertising)
        ->and($stored['Unsere Winteraktion']->needs_action)->toBeFalse()
        // Ansprechperson des Kunden, sonst kein Stichwort → Kunde.
        ->and($stored['Wand im Erdgeschoß']->category)->toBe(MailCategory::Customer)
        ->and($stored['Wand im Erdgeschoß']->customer_id)->toBe($gruber->id)
        // Ohne KI wird kein Nachrichtentext vorgehalten.
        ->and($stored->every(fn (InboxMessage $message): bool => $message->body === null))->toBeTrue()
        ->and($mailbox->refresh()->last_synced_at)->not->toBeNull()
        ->and($mailbox->last_error)->toBeNull();

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_contains($request->url(), '/v1.0/me/mailFolders/inbox/messages')
            && $request->hasHeader('Authorization', 'Bearer access-token')
            && $request->hasHeader('Prefer', 'outlook.body-content-type="text"')
            && preg_match('/^receivedDateTime ge \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $query['$filter'] ?? '') === 1
            && ($query['$orderby'] ?? '') === 'receivedDateTime desc';
    });

    // Ein zweiter Abruf derselben Nachrichten legt nichts doppelt an.
    app(CompanyContext::class)->clear();
    $this->post('/inbox/sync')->assertSessionHas('success', 'Keine neuen E-Mails.');
    app(CompanyContext::class)->set($company);

    expect(InboxMessage::query()->count())->toBe(4);
});

test('die ki sortiert nach, fasst zusammen und der nachrichtentext wird geleert', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);
    fakeMicrosoft([graphMail(['subject' => 'Wegen nächster Woche', 'bodyPreview' => 'Passt Dienstag 8 Uhr?'])]);

    $seen = [];
    fakeCategorizer(function (array $mails) use (&$seen): array {
        $seen = $mails;

        return array_map(fn (): CategorizedMail => new CategorizedMail(
            MailCategory::Appointment,
            'Maria Huber fragt, ob Dienstag 8 Uhr für die Besichtigung passt.',
            true,
        ), $mails);
    });

    $this->post('/inbox/sync')->assertSessionHas('success', '1 neue E-Mail abgerufen.');

    app(CompanyContext::class)->set($company);
    $message = InboxMessage::query()->sole();

    expect($message->category)->toBe(MailCategory::Appointment)
        ->and($message->summary)->toBe('Maria Huber fragt, ob Dienstag 8 Uhr für die Besichtigung passt.')
        ->and($message->needs_action)->toBeTrue()
        ->and($message->sorted_by)->toBe(InboxMessage::SORTED_BY_AI)
        ->and($message->body)->toBeNull()
        ->and($seen[$message->id]['subject'])->toBe('Wegen nächster Woche')
        ->and($seen[$message->id]['from'])->toBe('Maria Huber <maria.huber@example.com>')
        ->and($seen[$message->id]['text'])->toContain('Bad sanieren');
});

test('fällt die ki aus, bleibt die stichwort-sortierung stehen', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);
    fakeMicrosoft([graphMail()]);
    fakeCategorizer(fn (): array => throw new RuntimeException('KI nicht erreichbar'));

    $this->post('/inbox/sync')->assertSessionHas('success', '1 neue E-Mail abgerufen.');

    app(CompanyContext::class)->set($company);
    $message = InboxMessage::query()->sole();

    // Wartet weiter auf die KI – der nächste Lauf versucht es erneut.
    expect($message->category)->toBe(MailCategory::Inquiry)
        ->and($message->sorted_by)->toBe(InboxMessage::SORTED_BY_RULES)
        ->and($message->body)->not->toBeNull();
});

test('auf stichwörter gestellt: die ki wird nie gefragt und kein text vorgehalten', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id, 'ai_sorting' => false]);
    fakeMicrosoft([graphMail(), graphMail(['subject' => '2. Mahnung zur Rechnung 77', 'bodyPreview' => 'Bitte um Zahlung.'])]);
    Queue::fake();

    // Der KI-Schlüssel ist am Server vorhanden – die Firma will ihn nicht.
    test()->mock(MailCategorizer::class, function ($mock) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldNotReceive('categorize');
    });

    $this->post('/inbox/sync')->assertSessionHas('success', '2 neue E-Mails abgerufen.');
    Queue::assertNothingPushed();

    // Auch der Morgenabruf fragt die KI nicht.
    app(CompanyContext::class)->clear();
    $this->artisan('baupilot:fetch-mail')->assertSuccessful();

    $this->get('/start')->assertInertia(fn ($page) => $page
        ->has('messages', 2)
        ->where('messages.0.sorting', false)
        ->where('messages.0.summary', null)
        ->where('messages.1.sorting', false));

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored['Anfrage Badsanierung']->category)->toBe(MailCategory::Inquiry)
        ->and($stored['2. Mahnung zur Rechnung 77']->category)->toBe(MailCategory::Payment)
        ->and($stored['2. Mahnung zur Rechnung 77']->needs_action)->toBeTrue()
        ->and($stored->every(fn (InboxMessage $message): bool => $message->body === null
            && $message->sorted_by === InboxMessage::SORTED_BY_RULES))->toBeTrue();
});

test('ein abgelaufenes zugangstoken wird erneuert und das neue refresh-token gespeichert', function () {
    [, $company] = actingMember();
    $mailbox = Mailbox::factory()->create([
        'company_id' => $company->id,
        'access_token' => 'access-alt',
        'refresh_token' => 'refresh-alt',
        'token_expires_at' => now()->subMinute(),
    ]);
    fakeMicrosoft([graphMail()]);

    $this->post('/inbox/sync')->assertSessionHas('success');

    app(CompanyContext::class)->set($company);
    $mailbox->refresh();

    expect($mailbox->access_token)->toBe('access-neu')
        ->and($mailbox->refresh_token)->toBe('refresh-neu')
        ->and($mailbox->token_expires_at->isFuture())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/oauth2/v2.0/token')
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'refresh-alt');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/mailFolders/inbox/messages')
        && $request->hasHeader('Authorization', 'Bearer access-neu'));
});

test('ein widerrufener zugang wird gemeldet und am postfach vermerkt', function () {
    [, $company] = actingMember();
    $mailbox = Mailbox::factory()->create(['company_id' => $company->id, 'token_expires_at' => now()->subMinute()]);
    fakeMicrosoft(token: ['error' => 'invalid_grant', 'error_description' => 'AADSTS700082'], tokenStatus: 400);

    $this->from('/start')->post('/inbox/sync')
        ->assertRedirect('/start')
        ->assertSessionHas('error');

    app(CompanyContext::class)->set($company);

    expect($mailbox->refresh()->last_error)->toContain('neu verbinden')
        ->and(InboxMessage::query()->count())->toBe(0);
});

test('ohne verbundenes postfach gibt es einen hinweis statt eines abrufs', function () {
    actingMember();
    fakeMicrosoft();

    $this->post('/inbox/sync')->assertSessionHas('error', 'Es ist noch kein Postfach verbunden.');

    Http::assertNothingSent();
});

test('folgeseiten des posteingangs werden mitgelesen', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);

    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => str_contains($request->url(), 'skiptoken=seite2')
        ? Http::response(['value' => [graphMail(['subject' => 'Zweite Seite'])]])
        : Http::response([
            'value' => [graphMail(['subject' => 'Erste Seite'])],
            '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages?%24skiptoken=seite2',
        ]));

    $this->post('/inbox/sync')->assertSessionHas('success', '2 neue E-Mails abgerufen.');

    Http::assertSentCount(2);
});

test('alte nachrichten werden nach 30 tagen aus der app entfernt', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Uralt', 'received_at' => now()->subDays(31)]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Letzte Woche', 'received_at' => now()->subDays(6), 'body' => 'liegen geblieben']);
    fakeMicrosoft();

    $this->post('/inbox/sync')->assertSessionHas('success');

    app(CompanyContext::class)->set($company);

    expect(InboxMessage::query()->pluck('subject')->all())->toBe(['Letzte Woche'])
        ->and(InboxMessage::query()->sole()->body)->toBeNull();
});

test('der morgenabruf läuft je firma im eigenen mandanten', function () {
    $mitPostfach = Company::factory()->create();
    $ohnePostfach = Company::factory()->create();
    Mailbox::factory()->create(['company_id' => $mitPostfach->id]);
    fakeMicrosoft([graphMail(), graphMail(['subject' => 'Mahnung zur Rechnung 77'])]);

    $this->artisan('baupilot:fetch-mail')->assertSuccessful();

    expect(InboxMessage::withoutGlobalScopes()->where('company_id', $mitPostfach->id)->count())->toBe(2)
        ->and(InboxMessage::withoutGlobalScopes()->where('company_id', $ohnePostfach->id)->count())->toBe(0)
        ->and(InboxMessage::withoutGlobalScopes()->where('subject', 'Mahnung zur Rechnung 77')->sole()->category)->toBe(MailCategory::Payment);
});

test('ein fehler bei einer firma hält den morgenabruf der anderen nicht auf', function () {
    $kaputt = Company::factory()->create();
    $gesund = Company::factory()->create();
    Mailbox::factory()->create(['company_id' => $kaputt->id, 'access_token' => 'gesperrt']);
    Mailbox::factory()->create(['company_id' => $gesund->id]);

    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer gesperrt')
        ? Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401)
        : Http::response(['value' => [graphMail()]]));

    $this->artisan('baupilot:fetch-mail')->assertSuccessful();

    expect(InboxMessage::withoutGlobalScopes()->where('company_id', $gesund->id)->count())->toBe(1)
        ->and(Mailbox::withoutGlobalScopes()->where('company_id', $kaputt->id)->sole()->last_error)->toContain('neu verbinden');
});

test('html-nachrichten werden zu lesbarem text', function () {
    $html = '<html><head><style>p{color:red}</style></head><body><p>Guten&nbsp;Tag,</p><div>bitte um <b>R&uuml;ckruf</b>.<br>Danke</div><script>alert(1)</script></body></html>';

    expect(IncomingMail::plain($html, 'html'))->toBe("Guten Tag,\nbitte um Rückruf.\nDanke")
        // Auch wenn Microsoft HTML als „text" ausweist.
        ->and(IncomingMail::plain('<div>Hallo</div><div>Welt</div>', 'text'))->toBe("Hallo\nWelt")
        ->and(IncomingMail::plain("Zeile 1\r\n\r\n\r\n\r\nZeile 2  mit   Lücken", 'text'))->toBe("Zeile 1\n\nZeile 2 mit Lücken");
});

test('unvollständige nachrichten von microsoft werden übersprungen', function () {
    expect(IncomingMail::fromGraph(['subject' => 'ohne Kennung']))->toBeNull()
        ->and(IncomingMail::fromGraph(['id' => 'x', 'receivedDateTime' => 'kein Datum']))->toBeNull();

    $mail = IncomingMail::fromGraph(['id' => 'nur-graph-id', 'receivedDateTime' => '2026-12-30T05:12:00Z']);

    expect($mail)->not->toBeNull()
        ->and($mail->key)->toBe(sha1('nur-graph-id'))
        ->and($mail->fromEmail)->toBeNull()
        ->and($mail->subject)->toBe('');
});

test('stichwort-sortierung', function (string $subject, string $text, ?string $from, bool $customer, MailCategory $expected) {
    expect((new RuleCategorizer)->categorize($subject, $text, $from, $customer)->category)->toBe($expected);
})->with([
    'anfrage' => ['Anfrage Zubau', 'Bitte um Besichtigung', 'a@b.at', false, MailCategory::Inquiry],
    'bitte um angebot schlägt angebot' => ['Bitte um Angebot für Fassade', '', 'a@b.at', false, MailCategory::Inquiry],
    'lieferantenangebot' => ['Unser Angebot Nr. 4711', 'Anbei unser Angebot.', 'vertrieb@lieferant.at', false, MailCategory::Offer],
    'rechnung' => ['Rechnung RE-2026-12', '', 'a@b.at', false, MailCategory::Invoice],
    'mahnung schlägt rechnung' => ['1. Mahnung zu Rechnung RE-2026-12', '', 'a@b.at', false, MailCategory::Payment],
    'termin' => ['Baubesprechung am Montag', '', 'a@b.at', false, MailCategory::Appointment],
    'behörde' => ['Bescheid Bauanzeige', '', 'a@b.at', false, MailCategory::Authority],
    'bewerbung' => ['Bewerbung als Maurer', '', 'a@b.at', false, MailCategory::Application],
    'werbung nach absender' => ['Angebot der Woche', '', 'newsletter@shop.at', false, MailCategory::Advertising],
    'betreff zählt vor text' => ['Rechnung 12', 'Wir bitten um Besichtigung', 'a@b.at', false, MailCategory::Invoice],
    'bekannter kunde ohne stichwort' => ['Kurze Frage', 'Geht das?', 'a@b.at', true, MailCategory::Customer],
    'sonstiges' => ['Kurze Frage', 'Geht das?', 'a@b.at', false, MailCategory::Other],
]);

test('baustelle darf nicht abrufen', function () {
    actingMember(CompanyRole::Site);

    $this->post('/inbox/sync')->assertForbidden();
});
