<?php

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;

beforeEach(function () {
    config(['services.anthropic.key' => null]);
});

afterEach(function () {
    app(CompanyContext::class)->clear();
});

test('startseite zeigt büro und admin die offenen e-mails des postfachs', function (CompanyRole $role) {
    [, $company] = actingMember($role);
    app(CompanyContext::class)->set($company);
    Mailbox::factory()->create(['company_id' => $company->id, 'last_synced_at' => now()->subHour()]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'name' => 'Familie Huber']);
    InboxMessage::factory()->create([
        'company_id' => $company->id,
        'subject' => 'Anfrage Badsanierung',
        'category' => MailCategory::Inquiry,
        'needs_action' => true,
        'customer_id' => $customer->id,
        'received_at' => now()->subHours(2),
    ]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Schon erledigt', 'done_at' => now()->subDay(), 'received_at' => now()->subDays(2)]);
    InboxMessage::factory()->create(['company_id' => $company->id, 'subject' => 'Längst erledigt', 'done_at' => now()->subDays(9), 'received_at' => now()->subDays(10)]);
    app(CompanyContext::class)->clear();

    $this->get('/start')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('start')
            ->where('mailbox.address', 'office@example.at')
            ->where('canManageMailbox', $role === CompanyRole::Admin)
            ->has('categories', count(MailCategory::cases()))
            ->where('categories.0', ['value' => 'inquiry', 'label' => 'Kundenanfragen'])
            ->has('messages', 1)
            ->where('messages.0.subject', 'Anfrage Badsanierung')
            ->where('messages.0.category', 'inquiry')
            ->where('messages.0.needs_action', true)
            ->where('messages.0.done', false)
            ->where('messages.0.sorting', false)
            ->where('messages.0.customer.name', 'Familie Huber')
            ->missing('messages.0.body')
            ->where('doneCount', 1)
            ->where('showDone', false));

    // Mit „Erledigte anzeigen" kommen die der letzten 7 Tage dazu.
    $this->get('/start?erledigt=1')
        ->assertInertia(fn ($page) => $page
            ->has('messages', 2)
            ->where('messages.1.subject', 'Schon erledigt')
            ->where('messages.1.done', true)
            ->where('showDone', true));
})->with([CompanyRole::Admin, CompanyRole::Office]);

test('ohne postfach lädt die startseite zum verbinden ein', function () {
    actingMember(CompanyRole::Admin);

    $this->get('/start')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('start')
            ->where('mailbox', null)
            ->has('messages', 0));
});

test('die baustelle bleibt bei mein tag und sieht keine e-mails', function () {
    [, $company] = actingMember(CompanyRole::Site);
    $message = InboxMessage::factory()->create(['company_id' => $company->id]);

    $this->get('/start')->assertRedirect(route('dashboard'));
    $this->patch("/inbox/{$message->id}", ['done' => true])->assertForbidden();
    $this->post('/inbox/done')->assertForbidden();
});

test('ohne firma führt die startseite zum dashboard', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/start')->assertRedirect(route('dashboard'));
});

test('nach der anmeldung landet man auf der startseite', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('/start');
});

test('e-mail abhaken und wieder öffnen', function () {
    [$user, $company] = actingMember();
    $message = InboxMessage::factory()->create(['company_id' => $company->id]);

    $this->patch("/inbox/{$message->id}", ['done' => true])->assertRedirect();

    app(CompanyContext::class)->set($company);
    expect($message->refresh()->done_at)->not->toBeNull()
        ->and($message->done_by)->toBe($user->id);
    app(CompanyContext::class)->clear();

    $this->patch("/inbox/{$message->id}", ['done' => false])->assertRedirect();

    app(CompanyContext::class)->set($company);
    expect($message->refresh()->done_at)->toBeNull()
        ->and($message->done_by)->toBeNull();
});

test('von hand korrigierte kategorie bleibt und wird nicht mehr von der ki angefasst', function () {
    [, $company] = actingMember();
    $message = InboxMessage::factory()->create([
        'company_id' => $company->id,
        'category' => MailCategory::Other,
        'sorted_by' => InboxMessage::SORTED_BY_RULES,
        'body' => 'wartet auf die KI',
    ]);

    $this->patch("/inbox/{$message->id}", ['category' => 'invoice'])->assertRedirect();
    $this->patch("/inbox/{$message->id}", ['category' => 'gibt-es-nicht'])->assertSessionHasErrors('category');

    app(CompanyContext::class)->set($company);
    $message->refresh();

    expect($message->category)->toBe(MailCategory::Invoice)
        ->and($message->sorted_by)->toBe(InboxMessage::SORTED_BY_USER)
        ->and($message->body)->toBeNull();
});

test('alle erledigt: je kategorie oder alles offene', function () {
    [, $company] = actingMember();
    InboxMessage::factory()->count(3)->create(['company_id' => $company->id, 'category' => MailCategory::Advertising]);
    $invoice = InboxMessage::factory()->create(['company_id' => $company->id, 'category' => MailCategory::Invoice]);

    $this->post('/inbox/done', ['category' => 'advertising'])
        ->assertSessionHas('success', '3 E-Mails als erledigt markiert.');

    app(CompanyContext::class)->set($company);
    expect(InboxMessage::query()->whereNull('done_at')->pluck('id')->all())->toBe([$invoice->id]);
    app(CompanyContext::class)->clear();

    $this->post('/inbox/done')->assertSessionHas('success', '1 E-Mail als erledigt markiert.');

    app(CompanyContext::class)->set($company);
    expect(InboxMessage::query()->whereNull('done_at')->count())->toBe(0);
});

test('e-mails einer anderen firma sind weder sichtbar noch änderbar', function () {
    actingMember();
    $other = Company::factory()->create();
    $foreign = InboxMessage::factory()->create(['company_id' => $other->id, 'subject' => 'Fremd']);

    $this->get('/start')->assertInertia(fn ($page) => $page->has('messages', 0)->where('mailbox', null));
    $this->patch("/inbox/{$foreign->id}", ['done' => true])->assertNotFound();
    $this->post('/inbox/done')->assertSessionHas('success', '0 E-Mails als erledigt markiert.');

    expect(InboxMessage::withoutGlobalScopes()->find($foreign->id)->done_at)->toBeNull();
});
