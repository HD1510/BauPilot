<?php

use App\Enums\CompanyRole;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Support\Inbox\MailCategorizer;
use App\Support\Inbox\MicrosoftOAuth;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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

test('nur der administrator verwaltet das postfach', function (CompanyRole $role) {
    actingMember($role);

    $this->get('/mailbox')->assertForbidden();
    $this->post('/mailbox/connect')->assertForbidden();
    $this->get('/mailbox/callback?code=x&state=y')->assertForbidden();
    $this->patch('/mailbox', ['ai_sorting' => false])->assertForbidden();
    $this->delete('/mailbox')->assertForbidden();
})->with([CompanyRole::Office, CompanyRole::Site]);

test('postfachseite zeigt stand und umleitungsadresse', function () {
    actingMember(CompanyRole::Admin);

    $this->get('/mailbox')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('mailbox/show')
            ->where('configured', true)
            ->where('mailbox', null)
            ->where('aiAvailable', false)
            ->where('aiSorting', true)
            ->where('redirectUri', route('mailbox.callback')));
});

test('verbinden leitet zur microsoft-anmeldung weiter', function () {
    actingMember(CompanyRole::Admin);

    $response = $this->post('/mailbox/connect')->assertRedirect();

    $pending = session('mailbox_oauth');
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://login.microsoftonline.com/mandant-id/oauth2/v2.0/authorize?')
        ->and($query['client_id'])->toBe('client-id')
        ->and($query['response_type'])->toBe('code')
        ->and($query['redirect_uri'])->toBe(route('mailbox.callback'))
        ->and($query['scope'])->toBe('offline_access User.Read Mail.Read')
        ->and($query['state'])->toBe($pending['state'])
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['code_challenge'])->toBe(MicrosoftOAuth::challenge($pending['verifier']));
});

test('geteiltes postfach verlangt die zusätzliche leseberechtigung', function () {
    actingMember(CompanyRole::Admin);

    $response = $this->post('/mailbox/connect', ['shared_address' => 'Office@Firma.at'])->assertRedirect();

    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($query['scope'])->toBe('offline_access User.Read Mail.Read Mail.Read.Shared')
        ->and(session('mailbox_oauth')['shared_address'])->toBe('office@firma.at');

    $this->post('/mailbox/connect', ['shared_address' => 'keine-adresse'])
        ->assertSessionHasErrors('shared_address');
});

test('ohne eingerichtete app-registrierung gibt es keine weiterleitung', function () {
    config(['services.microsoft.client_secret' => null]);
    actingMember(CompanyRole::Admin);

    $this->from('/mailbox')->post('/mailbox/connect')
        ->assertRedirect('/mailbox')
        ->assertSessionHas('error');

    expect(session('mailbox_oauth'))->toBeNull();
});

test('rückruf speichert das postfach verschlüsselt und ruft sofort ab', function () {
    [$user, $company] = actingMember(CompanyRole::Admin);
    fakeMicrosoft([graphMail(), graphMail(['subject' => 'Rechnung 2026-118'])]);

    $this->withSession(['mailbox_oauth' => [
        'state' => 'zustand',
        'verifier' => 'pruefwert',
        'shared_address' => null,
        'company_id' => $company->id,
    ]])->get('/mailbox/callback?code=einmalcode&state=zustand')
        ->assertRedirect(route('start'))
        ->assertSessionHas('success');

    app(CompanyContext::class)->set($company);
    $mailbox = Mailbox::query()->sole();

    expect($mailbox->address)->toBe('office@firma.at')
        ->and($mailbox->shared_address)->toBeNull()
        ->and($mailbox->access_token)->toBe('access-neu')
        ->and($mailbox->refresh_token)->toBe('refresh-neu')
        ->and($mailbox->connected_by)->toBe($user->id)
        ->and($mailbox->last_synced_at)->not->toBeNull()
        ->and(InboxMessage::query()->count())->toBe(2);

    // In der Datenbank steht nie ein Token im Klartext.
    $raw = DB::table('mailboxes')->first();
    expect($raw->refresh_token)->not->toContain('refresh-neu')
        ->and($raw->access_token)->not->toContain('access-neu');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'mandant-id/oauth2/v2.0/token')
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'einmalcode'
        && $request['code_verifier'] === 'pruefwert'
        && $request['client_secret'] === 'client-secret'
        && $request['redirect_uri'] === route('mailbox.callback'));

    expect(session('mailbox_oauth'))->toBeNull();
});

test('rückruf für ein geteiltes postfach liest dessen posteingang', function () {
    [, $company] = actingMember(CompanyRole::Admin);
    fakeMicrosoft([graphMail()]);

    $this->withSession(['mailbox_oauth' => [
        'state' => 'zustand',
        'verifier' => 'pruefwert',
        'shared_address' => 'buero@firma.at',
        'company_id' => $company->id,
    ]])->get('/mailbox/callback?code=einmalcode&state=zustand')->assertRedirect(route('start'));

    app(CompanyContext::class)->set($company);

    expect(Mailbox::query()->sole()->shared_address)->toBe('buero@firma.at');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1.0/users/buero%40firma.at/mailFolders/inbox/messages'));
});

test('rückruf mit fremdem zustand wird abgewiesen', function (array $session, string $query) {
    [, $company] = actingMember(CompanyRole::Admin);
    fakeMicrosoft();

    $pending = $session === [] ? [] : ['mailbox_oauth' => [...$session, 'company_id' => $session['company_id'] ?? $company->id]];

    $this->withSession($pending)->get('/mailbox/callback?'.$query)
        ->assertRedirect(route('mailbox.show'))
        ->assertSessionHas('error');

    app(CompanyContext::class)->set($company);

    expect(Mailbox::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'kein zustand in der sitzung' => [[], 'code=x&state=zustand'],
    'falscher zustand' => [['state' => 'zustand', 'verifier' => 'v'], 'code=x&state=anders'],
    'andere firma' => [['state' => 'zustand', 'verifier' => 'v', 'company_id' => 999999], 'code=x&state=zustand'],
    'anmeldung abgebrochen' => [['state' => 'zustand', 'verifier' => 'v'], 'error=access_denied&state=zustand'],
]);

test('abgelehnter einmalcode wird als fehler gemeldet', function () {
    [, $company] = actingMember(CompanyRole::Admin);
    fakeMicrosoft(token: ['error' => 'invalid_grant', 'error_description' => 'AADSTS70008'], tokenStatus: 400);

    $this->withSession(['mailbox_oauth' => ['state' => 'zustand', 'verifier' => 'v', 'shared_address' => null, 'company_id' => $company->id]])
        ->get('/mailbox/callback?code=alt&state=zustand')
        ->assertRedirect(route('mailbox.show'))
        ->assertSessionHas('error');

    app(CompanyContext::class)->set($company);

    expect(Mailbox::query()->count())->toBe(0);
});

test('sortierung umstellen: ohne ki wird kein nachrichtentext mehr vorgehalten', function () {
    [, $company] = actingMember(CompanyRole::Admin);
    $mailbox = Mailbox::factory()->create(['company_id' => $company->id]);
    $waiting = InboxMessage::factory()->create([
        'company_id' => $company->id,
        'sorted_by' => InboxMessage::SORTED_BY_RULES,
        'body' => 'wartet auf die KI',
    ]);

    $this->patch('/mailbox', ['ai_sorting' => false])->assertSessionHas('success');
    $this->get('/mailbox')->assertInertia(fn ($page) => $page->where('aiSorting', false));

    app(CompanyContext::class)->set($company);
    expect($mailbox->refresh()->ai_sorting)->toBeFalse()
        ->and($waiting->refresh()->body)->toBeNull();
    app(CompanyContext::class)->clear();

    $this->patch('/mailbox', ['ai_sorting' => true])->assertSessionHas('success');
    $this->patch('/mailbox', ['ai_sorting' => 'vielleicht'])->assertSessionHasErrors('ai_sorting');

    app(CompanyContext::class)->set($company);
    expect($mailbox->refresh()->ai_sorting)->toBeTrue();
});

test('sortierung umstellen ohne postfach gibt einen hinweis', function () {
    actingMember(CompanyRole::Admin);

    $this->patch('/mailbox', ['ai_sorting' => false])->assertSessionHas('error', 'Es ist noch kein Postfach verbunden.');
});

test('beim verbinden gewählte stichwort-sortierung gilt schon für den ersten abruf', function () {
    [, $company] = actingMember(CompanyRole::Admin);
    config(['services.anthropic.key' => 'schluessel-vorhanden']);
    test()->mock(MailCategorizer::class, function ($mock) {
        $mock->shouldReceive('enabled')->andReturn(true);
        $mock->shouldNotReceive('categorize');
    });
    fakeMicrosoft([graphMail()]);

    $this->post('/mailbox/connect', ['ai_sorting' => false])->assertRedirect();
    $pending = session('mailbox_oauth');

    expect($pending['ai_sorting'])->toBeFalse();

    $this->get('/mailbox/callback?code=einmalcode&state='.$pending['state'])->assertRedirect(route('start'));

    app(CompanyContext::class)->set($company);

    expect(Mailbox::query()->sole()->ai_sorting)->toBeFalse()
        ->and(InboxMessage::query()->sole()->body)->toBeNull();
});

test('trennen entfernt zugang und abgerufene e-mails', function () {
    [, $company] = actingMember(CompanyRole::Admin);
    Mailbox::factory()->create(['company_id' => $company->id]);
    InboxMessage::factory()->count(3)->create(['company_id' => $company->id]);

    $this->delete('/mailbox')->assertRedirect(route('mailbox.show'));

    app(CompanyContext::class)->set($company);

    expect(Mailbox::query()->count())->toBe(0)
        ->and(InboxMessage::query()->count())->toBe(0);
});
