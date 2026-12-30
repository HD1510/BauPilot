<?php

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\MailPartnerLink;
use App\Models\Supplier;
use App\Support\Inbox\CategorizedMail;
use App\Support\Inbox\MailCategorizer;
use App\Support\Inbox\PartnerDirectory;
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
 * Stammdaten für die Erkennung: zwei Kunden, drei Lieferanten.
 *
 * @return array<string, Customer|Supplier>
 */
function partnerFixtures(Company $company): array
{
    app(CompanyContext::class)->set($company);

    $partners = [
        'huber' => Customer::factory()->create(['company_id' => $company->id, 'name' => 'Huber Maria', 'email' => 'Maria.Huber@gmail.com', 'vat_id' => null]),
        'wohnbau' => Customer::factory()->create(['company_id' => $company->id, 'name' => 'Wohnbau Steyr GmbH', 'email' => 'office@wohnbau-steyr.example', 'vat_id' => 'ATU12345678']),
        'privat' => Customer::factory()->create(['company_id' => $company->id, 'name' => 'Familie Aigner', 'email' => 'aigner@kleinprovider.example', 'vat_id' => null]),
        'berger' => Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Baustoffe Berger GmbH', 'email' => 'office@berger.example']),
        'mayr' => Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Stahlhandel Mayr', 'email' => null, 'notes' => "UID: ATU999\nE-Mail: Vertrieb@Mayr-Stahl.example"]),
        'maler' => Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Malerei Gruber', 'email' => 'maler.gruber@gmail.com']),
    ];

    CustomerContact::factory()->create(['company_id' => $company->id, 'customer_id' => $partners['wohnbau']->id, 'email' => 'bauleitung@wohnbau-technik.example']);

    return $partners;
}

test('absender werden an adresse, firmen-domain und namen erkannt', function (?string $email, ?string $name, ?string $expected, ?string $source) {
    $company = Company::factory()->create();
    $partners = partnerFixtures($company);

    $match = PartnerDirectory::load()->match($email, $name);

    if ($expected === null) {
        expect($match)->toBeNull();

        return;
    }

    expect($match)->not->toBeNull()
        ->and($match->name)->toBe($partners[$expected]->name)
        ->and($match->id)->toBe($partners[$expected]->id)
        ->and($match->source)->toBe($source);
})->with([
    'kundenadresse, schreibweise egal' => ['maria.huber@GMAIL.com', 'M. H.', 'huber', 'address'],
    'ansprechperson des kunden' => ['bauleitung@wohnbau-technik.example', null, 'wohnbau', 'address'],
    'lieferantenadresse' => ['office@berger.example', null, 'berger', 'address'],
    'adresse aus den notizen des lieferanten' => ['vertrieb@mayr-stahl.example', null, 'mayr', 'address'],
    'andere adresse derselben lieferanten-domain' => ['rechnung@berger.example', 'Rechnungswesen', 'berger', 'domain'],
    'domain eines firmenkunden (mit uid)' => ['technik@wohnbau-steyr.example', null, 'wohnbau', 'domain'],
    'domain aus den notizen' => ['buchhaltung@mayr-stahl.example', null, 'mayr', 'domain'],
    'privatkunde: fremde adresse derselben domain zählt nicht' => ['nachbar@kleinprovider.example', 'Nachbar', null, null],
    'freemail-domain zählt nie' => ['irgendwer@gmail.com', 'Irgendwer', null, null],
    'name in anderer reihenfolge' => ['neu@unbekannt.example', 'Maria Huber', 'huber', 'name'],
    'firmenname ohne rechtsform' => ['neu@unbekannt.example', 'Baustoffe Berger', 'berger', 'name'],
    'firmenname im absender enthalten' => ['neu@unbekannt.example', 'Rechnung | Baustoffe Berger GmbH', 'berger', 'name'],
    'umlaute und schreibweise' => ['neu@unbekannt.example', 'STAHLHANDEL MAYR', 'mayr', 'name'],
    'nur der nachname reicht nicht' => ['neu@unbekannt.example', 'Thomas Huber', null, null],
    'unbekannt' => ['neu@unbekannt.example', 'Niemand Bekanntes', null, null],
    'ohne absender' => [null, null, null, null],
]);

test('mehrdeutige hinweise ordnen lieber nicht zu', function () {
    $company = Company::factory()->create();
    app(CompanyContext::class)->set($company);
    // Zwei Lieferanten in derselben Domain, Kunde und Lieferant mit gleichem Namen.
    Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Konzern Nord', 'email' => 'nord@konzern.example']);
    Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Konzern Süd', 'email' => 'sued@konzern.example']);
    Customer::factory()->create(['company_id' => $company->id, 'name' => 'Zimmerei Wimmer', 'email' => null]);
    Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Zimmerei Wimmer GmbH', 'email' => null]);

    $directory = PartnerDirectory::load();

    expect($directory->match('zentrale@konzern.example', 'Zentrale'))->toBeNull()
        ->and($directory->match('x@unbekannt.example', 'Zimmerei Wimmer'))->toBeNull()
        ->and($directory->match('nord@konzern.example', null)?->name)->toBe('Konzern Nord');
});

test('archivierte partner werden nicht mehr zugeordnet', function () {
    $company = Company::factory()->create();
    app(CompanyContext::class)->set($company);
    Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Alt Lieferant', 'email' => 'alt@lieferant.example', 'active' => false]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'name' => 'Alt Kunde', 'email' => 'alt@kunde.example']);
    CustomerContact::factory()->create(['company_id' => $company->id, 'customer_id' => $customer->id, 'email' => 'kontakt@kunde.example']);
    $customer->delete();

    $directory = PartnerDirectory::load();

    expect($directory->match('alt@lieferant.example', 'Alt Lieferant'))->toBeNull()
        ->and($directory->match('alt@kunde.example', 'Alt Kunde'))->toBeNull()
        ->and($directory->match('kontakt@kunde.example', null))->toBeNull();
});

test('beim abruf werden kunden und lieferanten zugeordnet', function () {
    [, $company] = actingMember();
    $partners = partnerFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();

    $from = fn (string $name, string $address): array => ['emailAddress' => ['name' => $name, 'address' => $address]];
    fakeMicrosoft([
        graphMail(['subject' => 'Kurze Rückfrage', 'bodyPreview' => 'Passt das so?', 'from' => $from('Rechnungswesen', 'rechnung@berger.example')]),
        graphMail(['subject' => 'Rechnung 4711', 'bodyPreview' => 'Anbei.', 'from' => $from('Vertrieb', 'vertrieb@mayr-stahl.example')]),
        graphMail(['subject' => 'Noch eine Frage', 'bodyPreview' => 'Geht das?', 'from' => $from('Maria Huber', 'privat@unbekannt.example')]),
        graphMail(['subject' => 'Guten Tag', 'bodyPreview' => 'Wir kennen uns nicht.', 'from' => $from('Fremder', 'fremd@unbekannt.example')]),
    ]);

    $this->post('/inbox/sync')->assertSessionHas('success', '4 neue E-Mails abgerufen.');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored['Kurze Rückfrage']->supplier_id)->toBe($partners['berger']->id)
        ->and($stored['Kurze Rückfrage']->customer_id)->toBeNull()
        ->and($stored['Kurze Rückfrage']->partner_source)->toBe('domain')
        // Bekannter Lieferant ohne Stichwort → Angebote & Lieferanten.
        ->and($stored['Kurze Rückfrage']->category)->toBe(MailCategory::Offer)
        ->and($stored['Rechnung 4711']->supplier_id)->toBe($partners['mayr']->id)
        ->and($stored['Rechnung 4711']->partner_source)->toBe('address')
        ->and($stored['Rechnung 4711']->category)->toBe(MailCategory::Invoice)
        ->and($stored['Noch eine Frage']->customer_id)->toBe($partners['huber']->id)
        ->and($stored['Noch eine Frage']->partner_source)->toBe('name')
        ->and($stored['Noch eine Frage']->category)->toBe(MailCategory::Customer)
        ->and($stored['Guten Tag']->customer_id)->toBeNull()
        ->and($stored['Guten Tag']->supplier_id)->toBeNull()
        ->and($stored['Guten Tag']->partner_source)->toBeNull();

    app(CompanyContext::class)->clear();

    $this->get('/start')->assertInertia(fn ($page) => $page
        ->has('messages', 4)
        ->missing('partners')
        ->where('messages', fn ($messages) => collect($messages)->firstWhere('subject', 'Rechnung 4711')['supplier']['name'] === 'Stahlhandel Mayr'
            && collect($messages)->firstWhere('subject', 'Rechnung 4711')['partner_source'] === 'address'
            && collect($messages)->firstWhere('subject', 'Noch eine Frage')['customer']['name'] === 'Huber Maria'
            && collect($messages)->firstWhere('subject', 'Guten Tag')['supplier'] === null)
        // Die Auswahlliste kommt erst auf Anforderung.
        ->reloadOnly('partners', fn ($reload) => $reload
            ->has('partners', 6)
            ->where('partners.0', ['key' => 'customer:'.$partners['privat']->id, 'kind' => 'customer', 'name' => 'Familie Aigner'])));
});

test('die ki erfährt, welcher kunde oder lieferant schreibt', function () {
    [, $company] = actingMember();
    partnerFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();
    fakeMicrosoft([
        graphMail(['subject' => 'Vom Lieferanten', 'from' => ['emailAddress' => ['name' => 'Berger', 'address' => 'office@berger.example']]]),
        graphMail(['subject' => 'Von der Kundin', 'from' => ['emailAddress' => ['name' => 'Maria', 'address' => 'maria.huber@gmail.com']]]),
        graphMail(['subject' => 'Von niemandem', 'from' => ['emailAddress' => ['name' => 'Fremd', 'address' => 'fremd@unbekannt.example']]]),
    ]);

    $seen = [];
    test()->mock(MailCategorizer::class, function ($mock) use (&$seen) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldReceive('categorize')->andReturnUsing(function (array $mails) use (&$seen): array {
            $seen = collect($mails)->pluck('partner', 'subject')->all();

            return array_map(fn (): CategorizedMail => new CategorizedMail(MailCategory::Other, 'Kurz.', false), $mails);
        });
    });

    $this->post('/inbox/sync')->assertSessionHas('success');

    expect($seen)->toEqual([
        'Vom Lieferanten' => 'Lieferant Baustoffe Berger GmbH',
        'Von der Kundin' => 'Kunde Huber Maria',
        'Von niemandem' => null,
    ]);
});

test('von hand zuordnen merkt sich den absender – auch für künftige e-mails', function () {
    [, $company] = actingMember();
    $partners = partnerFixtures($company);
    Mailbox::factory()->create(['company_id' => $company->id]);
    $make = fn (array $attributes): InboxMessage => InboxMessage::factory()->create([
        'company_id' => $company->id,
        'from_email' => 'einkauf@neue-firma.example',
        ...$attributes,
    ]);
    $message = $make(['subject' => 'Diese']);
    $sameSender = $make(['subject' => 'Gleicher Absender', 'done_at' => now()]);
    $otherSender = $make(['subject' => 'Anderer Absender', 'from_email' => 'wer@anders.example']);
    app(CompanyContext::class)->clear();

    $this->patch("/inbox/{$message->id}", ['partner' => 'supplier:'.$partners['berger']->id])
        ->assertSessionHas('success', 'Zugeordnet zu Baustoffe Berger GmbH. 1 weitere E-Mail dieses Absenders wurde mit zugeordnet.');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->supplier_id)->toBe($partners['berger']->id)
        ->and($message->partner_source)->toBe('manual')
        ->and($sameSender->refresh()->supplier_id)->toBe($partners['berger']->id)
        ->and($sameSender->partner_source)->toBe('address')
        ->and($otherSender->refresh()->supplier_id)->toBeNull()
        ->and(MailPartnerLink::query()->sole()->address)->toBe('einkauf@neue-firma.example')
        ->and(MailPartnerLink::query()->sole()->supplier_id)->toBe($partners['berger']->id);

    // Die nächste E-Mail dieser Adresse wird von selbst zugeordnet.
    app(CompanyContext::class)->clear();
    fakeMicrosoft([graphMail(['subject' => 'Neu am Morgen', 'from' => ['emailAddress' => ['name' => 'Einkauf', 'address' => 'Einkauf@Neue-Firma.example']]])]);
    $this->post('/inbox/sync')->assertSessionHas('success', '1 neue E-Mail abgerufen.');

    app(CompanyContext::class)->set($company);
    $new = InboxMessage::query()->where('subject', 'Neu am Morgen')->sole();

    expect($new->supplier_id)->toBe($partners['berger']->id)
        ->and($new->partner_source)->toBe('address');

    // Umhängen auf einen Kunden ersetzt die gemerkte Zuordnung.
    app(CompanyContext::class)->clear();
    $this->patch("/inbox/{$message->id}", ['partner' => 'customer:'.$partners['wohnbau']->id])->assertSessionHas('success');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->customer_id)->toBe($partners['wohnbau']->id)
        ->and($message->supplier_id)->toBeNull()
        ->and($new->refresh()->customer_id)->toBe($partners['wohnbau']->id)
        ->and($new->supplier_id)->toBeNull()
        ->and(MailPartnerLink::query()->sole()->customer_id)->toBe($partners['wohnbau']->id)
        ->and(MailPartnerLink::query()->sole()->supplier_id)->toBeNull();
});

test('zuordnung lösen vergisst den gemerkten absender', function () {
    [, $company] = actingMember();
    $partners = partnerFixtures($company);
    $attributes = ['company_id' => $company->id, 'from_email' => 'einkauf@neue-firma.example', 'supplier_id' => $partners['berger']->id];
    $message = InboxMessage::factory()->create([...$attributes, 'partner_source' => 'manual']);
    $sameSender = InboxMessage::factory()->create([...$attributes, 'partner_source' => 'address']);
    $otherSender = InboxMessage::factory()->create([...$attributes, 'from_email' => 'office@berger.example', 'partner_source' => 'address']);
    MailPartnerLink::query()->create(['address' => 'einkauf@neue-firma.example', 'supplier_id' => $partners['berger']->id]);
    app(CompanyContext::class)->clear();

    $this->patch("/inbox/{$message->id}", ['partner' => null])->assertSessionHas('success', 'Zuordnung gelöst.');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->supplier_id)->toBeNull()
        ->and($message->partner_source)->toBeNull()
        ->and($sameSender->refresh()->supplier_id)->toBeNull()
        // Andere Adressen desselben Lieferanten bleiben zugeordnet.
        ->and($otherSender->refresh()->supplier_id)->toBe($partners['berger']->id)
        ->and(MailPartnerLink::query()->count())->toBe(0);
});

test('zuordnen zu fremden oder unbekannten partnern wird abgelehnt', function () {
    [, $company] = actingMember();
    $message = InboxMessage::factory()->create(['company_id' => $company->id]);
    $foreign = Supplier::factory()->create(['company_id' => Company::factory()->create()->id]);

    $this->patch("/inbox/{$message->id}", ['partner' => 'supplier:'.$foreign->id])->assertSessionHasErrors('partner');
    $this->patch("/inbox/{$message->id}", ['partner' => 'supplier:999999'])->assertSessionHasErrors('partner');
    $this->patch("/inbox/{$message->id}", ['partner' => 'mitarbeiter:1'])->assertSessionHasErrors('partner');

    app(CompanyContext::class)->set($company);

    expect($message->refresh()->supplier_id)->toBeNull()
        ->and(MailPartnerLink::query()->count())->toBe(0);
});

test('stammdatenseiten zeigen die zugeordneten e-mails – der baustelle nicht', function () {
    [$user, $company] = actingMember();
    app(CompanyContext::class)->set($company);
    $customer = Customer::factory()->create(['company_id' => $company->id]);
    $supplier = Supplier::factory()->create(['company_id' => $company->id]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'customer_id' => $customer->id, 'subject' => 'Vom Kunden', 'summary' => 'Kurzfassung', 'category' => MailCategory::Inquiry]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'subject' => 'Vom Lieferanten', 'summary' => null, 'preview' => 'Anfang der E-Mail', 'done_at' => now()]);
    app(CompanyContext::class)->clear();

    $this->get("/customers/{$customer->id}/edit")->assertInertia(fn ($page) => $page
        ->has('mails', 1)
        ->where('mails.0.subject', 'Vom Kunden')
        ->where('mails.0.summary', 'Kurzfassung')
        ->where('mails.0.category', 'Kundenanfragen')
        ->where('mails.0.done', false));

    $this->get("/suppliers/{$supplier->id}/edit")->assertInertia(fn ($page) => $page
        ->has('mails', 1)
        ->where('mails.0.subject', 'Vom Lieferanten')
        ->where('mails.0.summary', 'Anfang der E-Mail')
        ->where('mails.0.done', true));

    $company->users()->updateExistingPivot($user->id, ['role' => CompanyRole::Site->value]);

    $this->get("/customers/{$customer->id}/edit")->assertInertia(fn ($page) => $page->where('mails', null));
    $this->get("/suppliers/{$supplier->id}/edit")->assertInertia(fn ($page) => $page->where('mails', null));
});

test('lieferanten haben eine e-mail-adresse in den stammdaten', function () {
    [, $company] = actingMember();
    $supplier = Supplier::factory()->create(['company_id' => $company->id, 'name' => 'Baustoffe Berger GmbH']);
    $data = ['name' => 'Baustoffe Berger GmbH', 'payment_target_days' => 30, 'lock_version' => $supplier->lock_version];

    $this->patch("/suppliers/{$supplier->id}", [...$data, 'email' => 'keine-adresse'])->assertSessionHasErrors('email');
    $this->patch("/suppliers/{$supplier->id}", [...$data, 'email' => 'office@berger.example'])->assertSessionHasNoErrors();

    $this->get("/suppliers/{$supplier->id}/edit")->assertInertia(fn ($page) => $page->where('supplier.email', 'office@berger.example'));
});
