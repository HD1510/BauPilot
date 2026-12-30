<?php

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\MailRule;
use App\Support\Inbox\CategorizedMail;
use App\Support\Inbox\MailCategorizer;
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

test('büro legt regeln an, gleiche muster werden überschrieben statt verdoppelt', function () {
    [$user, $company] = actingMember(CompanyRole::Office);

    $this->post('/inbox/rules', ['kind' => 'sender', 'pattern' => '  Berger.AT ', 'category' => 'invoice'])
        ->assertSessionHas('success', 'Regel gespeichert.');
    $this->post('/inbox/rules', ['kind' => 'keyword', 'pattern' => 'Liefer   Schein', 'category' => 'appointment'])
        ->assertSessionHasNoErrors();
    // Dasselbe Muster noch einmal → nur die Kategorie ändert sich.
    $this->post('/inbox/rules', ['kind' => 'sender', 'pattern' => 'berger.at', 'category' => 'offer'])
        ->assertSessionHasNoErrors();

    app(CompanyContext::class)->set($company);
    $rules = MailRule::query()->orderBy('id')->get();

    expect($rules)->toHaveCount(2)
        ->and($rules[0]->pattern)->toBe('berger.at')
        ->and($rules[0]->category)->toBe(MailCategory::Offer)
        ->and($rules[0]->created_by)->toBe($user->id)
        ->and($rules[1]->pattern)->toBe('liefer schein')
        ->and($rules[1]->kind)->toBe(MailRule::KIND_KEYWORD);
});

test('unbrauchbare regeln werden abgelehnt', function (array $input, string $field) {
    actingMember();

    $this->post('/inbox/rules', $input)->assertSessionHasErrors($field);
})->with([
    'zu kurz' => [['kind' => 'keyword', 'pattern' => ' ab ', 'category' => 'invoice'], 'pattern'],
    'leer' => [['kind' => 'keyword', 'pattern' => '   ', 'category' => 'invoice'], 'pattern'],
    'zu lang' => [['kind' => 'keyword', 'pattern' => str_repeat('x', 101), 'category' => 'invoice'], 'pattern'],
    'unbekannte art' => [['kind' => 'regex', 'pattern' => 'rechnung', 'category' => 'invoice'], 'kind'],
    'unbekannte kategorie' => [['kind' => 'keyword', 'pattern' => 'rechnung', 'category' => 'wichtig'], 'category'],
]);

test('regelseite zeigt eigene regeln in rangfolge und die eingebauten stichwörter', function () {
    [, $company] = actingMember();
    MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'keyword', 'pattern' => 'lieferschein', 'category' => MailCategory::Appointment]);
    MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'berger.at', 'category' => MailCategory::Invoice]);
    MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'mahnwesen@berger.at', 'category' => MailCategory::Payment]);

    $this->get('/inbox/rules')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inbox/rules')
            ->has('rules', 3)
            // Absender vor Wörtern, das längere Muster zuerst.
            ->where('rules.0.pattern', 'mahnwesen@berger.at')
            ->where('rules.1.pattern', 'berger.at')
            ->where('rules.2.pattern', 'lieferschein')
            ->has('categories', count(MailCategory::cases()))
            ->where('builtin.0.label', 'Mahnungen & Zahlungen')
            ->where('builtin.0.keywords.0', 'mahnung'));
});

test('eigene regeln gehen beim abruf vor der eingebauten stichwortliste', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);
    $berger = MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'berger.at', 'category' => MailCategory::Invoice]);
    $mahnwesen = MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'mahnwesen@berger.at', 'category' => MailCategory::Payment]);
    $schein = MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'keyword', 'pattern' => 'lieferschein', 'category' => MailCategory::Appointment]);
    $name = MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'steuerkanzlei', 'category' => MailCategory::Authority]);

    $from = fn (string $name, string $address): array => ['emailAddress' => ['name' => $name, 'address' => $address]];
    fakeMicrosoft([
        // Eingebaut wäre das „Angebot" → eigene Absender-Regel gewinnt.
        graphMail(['subject' => 'Unser Angebot der Woche', 'bodyPreview' => 'Preise anbei.', 'from' => $from('Berger', 'Vertrieb@Berger.at')]),
        // Zwei Absender-Regeln treffen → die genauere gewinnt.
        graphMail(['subject' => 'Offene Rechnung', 'bodyPreview' => 'Bitte begleichen.', 'from' => $from('Berger', 'mahnwesen@berger.at')]),
        // Wort-Regel im Betreff, Großschreibung egal.
        graphMail(['subject' => 'LIEFERSCHEIN 4411', 'bodyPreview' => 'Anbei.', 'from' => $from('Fenster Hofer', 'dispo@hofer.example')]),
        // Absender-Regel schlägt Wort-Regel.
        graphMail(['subject' => 'Lieferschein und Rechnung', 'bodyPreview' => 'Anbei.', 'from' => $from('Berger', 'office@berger.at')]),
        // Absender-Regel über den angezeigten Namen.
        graphMail(['subject' => 'Unterlagen Jahresabschluss', 'bodyPreview' => 'Bitte bis Freitag.', 'from' => $from('Steuerkanzlei Moser', 'office@moser.example')]),
        // Keine eigene Regel → eingebaute Stichwörter.
        graphMail(['subject' => 'Bewerbung als Polier', 'bodyPreview' => 'Lebenslauf anbei.', 'from' => $from('Jan Novak', 'jan@example.com')]),
    ]);

    $this->post('/inbox/sync')->assertSessionHas('success', '6 neue E-Mails abgerufen.');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored['Unser Angebot der Woche']->category)->toBe(MailCategory::Invoice)
        ->and($stored['Unser Angebot der Woche']->mail_rule_id)->toBe($berger->id)
        ->and($stored['Offene Rechnung']->category)->toBe(MailCategory::Payment)
        ->and($stored['Offene Rechnung']->mail_rule_id)->toBe($mahnwesen->id)
        ->and($stored['Offene Rechnung']->needs_action)->toBeTrue()
        ->and($stored['LIEFERSCHEIN 4411']->category)->toBe(MailCategory::Appointment)
        ->and($stored['LIEFERSCHEIN 4411']->mail_rule_id)->toBe($schein->id)
        ->and($stored['Lieferschein und Rechnung']->category)->toBe(MailCategory::Invoice)
        ->and($stored['Unterlagen Jahresabschluss']->category)->toBe(MailCategory::Authority)
        ->and($stored['Unterlagen Jahresabschluss']->mail_rule_id)->toBe($name->id)
        ->and($stored['Bewerbung als Polier']->category)->toBe(MailCategory::Application)
        ->and($stored['Bewerbung als Polier']->mail_rule_id)->toBeNull();
});

test('mit ki bleibt die kategorie der eigenen regel, die ki liefert nur die kurzfassung', function () {
    [, $company] = actingMember();
    Mailbox::factory()->create(['company_id' => $company->id]);
    MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'berger.at', 'category' => MailCategory::Invoice]);
    fakeMicrosoft([
        graphMail(['subject' => 'Dokument 4711', 'from' => ['emailAddress' => ['name' => 'Berger', 'address' => 'office@berger.at']]]),
        graphMail(['subject' => 'Ohne Regel']),
    ]);
    test()->mock(MailCategorizer::class, function ($mock) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldReceive('categorize')->andReturnUsing(fn (array $mails): array => array_map(
            fn (): CategorizedMail => new CategorizedMail(MailCategory::Advertising, 'Kurzfassung der KI.', true),
            $mails,
        ));
    });

    $this->post('/inbox/sync')->assertSessionHas('success');

    app(CompanyContext::class)->set($company);
    $stored = InboxMessage::query()->get()->keyBy('subject');

    expect($stored['Dokument 4711']->category)->toBe(MailCategory::Invoice)
        ->and($stored['Dokument 4711']->summary)->toBe('Kurzfassung der KI.')
        ->and($stored['Dokument 4711']->needs_action)->toBeTrue()
        ->and($stored['Dokument 4711']->sorted_by)->toBe(InboxMessage::SORTED_BY_AI)
        ->and($stored['Ohne Regel']->category)->toBe(MailCategory::Advertising);
});

test('eine neue regel ordnet offene e-mails sofort neu ein', function () {
    [, $company] = actingMember();
    $make = fn (array $attributes): InboxMessage => InboxMessage::factory()->create([
        'company_id' => $company->id,
        'from_email' => 'office@berger.at',
        'category' => MailCategory::Other,
        'sorted_by' => InboxMessage::SORTED_BY_RULES,
        ...$attributes,
    ]);
    $open = $make(['subject' => 'Offen']);
    $second = $make(['subject' => 'Auch offen', 'sorted_by' => InboxMessage::SORTED_BY_AI, 'needs_action' => false]);
    $done = $make(['subject' => 'Erledigt', 'done_at' => now()]);
    $byHand = $make(['subject' => 'Von Hand', 'sorted_by' => InboxMessage::SORTED_BY_USER, 'category' => MailCategory::Offer]);
    $other = $make(['subject' => 'Anderer Absender', 'from_email' => 'info@hofer.example']);

    $this->post('/inbox/rules', ['kind' => 'sender', 'pattern' => 'berger.at', 'category' => 'payment'])
        ->assertSessionHas('success', 'Regel gespeichert. 2 offene E-Mails neu eingeordnet.');

    app(CompanyContext::class)->set($company);
    $rule = MailRule::query()->sole();

    expect($open->refresh()->category)->toBe(MailCategory::Payment)
        ->and($open->mail_rule_id)->toBe($rule->id)
        // Ohne KI gilt die Pauschale der Kategorie …
        ->and($open->needs_action)->toBeTrue()
        // … die Einschätzung der KI bleibt dagegen stehen.
        ->and($second->refresh()->category)->toBe(MailCategory::Payment)
        ->and($second->needs_action)->toBeFalse()
        ->and($done->refresh()->category)->toBe(MailCategory::Other)
        ->and($byHand->refresh()->category)->toBe(MailCategory::Offer)
        ->and($other->refresh()->category)->toBe(MailCategory::Other);
});

test('entfernte regel lässt eingeordnete e-mails, wo sie sind', function () {
    [, $company] = actingMember();
    $rule = MailRule::factory()->create(['company_id' => $company->id, 'kind' => 'sender', 'pattern' => 'berger.at', 'category' => MailCategory::Invoice]);
    $message = InboxMessage::factory()->create(['company_id' => $company->id, 'category' => MailCategory::Invoice, 'mail_rule_id' => $rule->id]);

    $this->delete("/inbox/rules/{$rule->id}")->assertSessionHas('success');

    app(CompanyContext::class)->set($company);

    expect(MailRule::query()->count())->toBe(0)
        ->and($message->refresh()->category)->toBe(MailCategory::Invoice)
        ->and($message->mail_rule_id)->toBeNull();
});

test('baustelle und fremde firmen kommen nicht an die regeln', function () {
    $other = Company::factory()->create();
    $foreign = MailRule::factory()->create(['company_id' => $other->id]);

    actingMember(CompanyRole::Site);
    $this->get('/inbox/rules')->assertForbidden();
    $this->post('/inbox/rules', ['kind' => 'keyword', 'pattern' => 'rechnung', 'category' => 'invoice'])->assertForbidden();
    $this->delete("/inbox/rules/{$foreign->id}")->assertNotFound();

    actingMember(CompanyRole::Office);
    $this->get('/inbox/rules')->assertInertia(fn ($page) => $page->has('rules', 0));
    $this->delete("/inbox/rules/{$foreign->id}")->assertNotFound();

    expect(MailRule::withoutGlobalScopes()->count())->toBe(1);
});
