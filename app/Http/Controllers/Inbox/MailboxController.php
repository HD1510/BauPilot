<?php

namespace App\Http\Controllers\Inbox;

use App\Http\Controllers\Controller;
use App\Jobs\SortInboxMessages;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\MailboxException;
use App\Support\Inbox\MailCategorizer;
use App\Support\Inbox\MicrosoftGraph;
use App\Support\Inbox\MicrosoftOAuth;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Firmenpostfach verbinden und trennen (nur admin). Die Anmeldung läuft
 * über Microsoft; BauPilot bekommt nie ein Passwort zu sehen.
 */
class MailboxController extends Controller
{
    private const SESSION_KEY = 'mailbox_oauth';

    public function show(MicrosoftOAuth $oauth, MailCategorizer $ai): Response
    {
        Gate::authorize('manage', Mailbox::class);

        $mailbox = Mailbox::query()->first();

        return Inertia::render('mailbox/show', [
            'configured' => $oauth->configured(),
            'redirectUri' => $oauth->redirectUri(),
            // aiAvailable: am Server eingerichtet; aiSorting: von der Firma gewählt.
            'aiAvailable' => $ai->enabled(),
            'aiSorting' => $mailbox === null ? true : $mailbox->ai_sorting,
            'mailbox' => $mailbox === null ? null : [
                'address' => $mailbox->address,
                'shared_address' => $mailbox->shared_address,
                'last_synced_at' => $mailbox->last_synced_at?->toIso8601String(),
                'last_error' => $mailbox->last_error,
            ],
        ]);
    }

    public function connect(Request $request, CompanyContext $context, MicrosoftOAuth $oauth): SymfonyResponse
    {
        Gate::authorize('manage', Mailbox::class);

        $validated = $request->validate([
            'shared_address' => ['nullable', 'email', 'max:255'],
            'ai_sorting' => ['sometimes', 'boolean'],
        ], [
            'shared_address.email' => 'Bitte eine gültige E-Mail-Adresse für das geteilte Postfach eingeben.',
            'shared_address.max' => 'Die Adresse des geteilten Postfachs ist zu lang.',
        ]);

        if (! $oauth->configured()) {
            return back()->with('error', 'Die Microsoft-Anbindung ist am Server noch nicht eingerichtet.');
        }

        $state = Str::random(40);
        $verifier = Str::random(64);
        $shared = mb_strtolower(trim((string) ($validated['shared_address'] ?? ''))) ?: null;

        // Zustand der Anmeldung: wird im Rückruf geprüft und verbraucht.
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'shared_address' => $shared,
            'ai_sorting' => (bool) ($validated['ai_sorting'] ?? true),
            'company_id' => $context->requireId(),
        ]);

        return Inertia::location($oauth->authorizeUrl($state, $verifier, $shared !== null));
    }

    public function callback(
        Request $request,
        CompanyContext $context,
        MicrosoftOAuth $oauth,
        MicrosoftGraph $graph,
        InboxSync $sync,
    ): RedirectResponse {
        Gate::authorize('manage', Mailbox::class);

        /** @var array{state?: string, verifier?: string, shared_address?: string|null, ai_sorting?: bool, company_id?: int}|null $pending */
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = (string) $request->query('state');

        if (
            ! is_array($pending)
            || $state === ''
            || ! hash_equals((string) ($pending['state'] ?? ''), $state)
            || ($pending['company_id'] ?? null) !== $context->requireId()
        ) {
            return redirect()->route('mailbox.show')
                ->with('error', 'Die Anmeldung konnte nicht zugeordnet werden. Bitte erneut verbinden.');
        }

        if ($request->query('error') !== null || ! is_string($request->query('code'))) {
            return redirect()->route('mailbox.show')->with('error', $request->query('error') === 'access_denied'
                ? 'Die Anmeldung wurde abgebrochen oder der Lesezugriff nicht erlaubt.'
                : 'Die Anmeldung bei Microsoft ist fehlgeschlagen. Bitte erneut versuchen.');
        }

        try {
            $tokens = $oauth->exchangeCode($request->query('code'), (string) ($pending['verifier'] ?? ''));
            $profile = $graph->profile($tokens->accessToken);
        } catch (MailboxException $e) {
            return redirect()->route('mailbox.show')->with('error', $e->getMessage());
        }

        if ($tokens->refreshToken === null) {
            return redirect()->route('mailbox.show')
                ->with('error', 'Microsoft hat keinen dauerhaften Zugriff erteilt. Bitte erneut verbinden und allen Punkten zustimmen.');
        }

        $shared = $pending['shared_address'] ?? null;

        $mailbox = Mailbox::query()->first() ?? new Mailbox;
        $mailbox->fill([
            'provider' => 'microsoft',
            'address' => $profile['address'],
            'shared_address' => $shared === $profile['address'] ? null : $shared,
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken,
            'token_expires_at' => $tokens->expiresAt,
            'last_error' => null,
            'connected_by' => $request->user()?->id,
        ])->save();

        // Die gewählte Sortierung gilt schon für den ersten Abruf gleich unten.
        $sync->setAiSorting($mailbox, (bool) ($pending['ai_sorting'] ?? $mailbox->ai_sorting));

        // Gleich der erste Abruf, damit die Startseite nicht leer bleibt.
        try {
            $new = $sync->fetch($mailbox);
        } catch (MailboxException $e) {
            return redirect()->route('mailbox.show')
                ->with('error', "Das Postfach ist verbunden, der erste Abruf ist aber fehlgeschlagen: {$e->getMessage()}");
        }

        if ($sync->pendingCount() > 0) {
            SortInboxMessages::dispatch($context->requireId());
        }

        return redirect()->route('start')->with('success', "Postfach {$mailbox->readAddress()} verbunden – {$new} E-Mails der letzten Tage abgerufen.");
    }

    public function update(Request $request, InboxSync $sync): RedirectResponse
    {
        Gate::authorize('manage', Mailbox::class);

        $validated = $request->validate([
            'ai_sorting' => ['required', 'boolean'],
        ], [], ['ai_sorting' => 'Sortierung']);

        $mailbox = Mailbox::query()->first();

        if ($mailbox === null) {
            return back()->with('error', 'Es ist noch kein Postfach verbunden.');
        }

        $enabled = (bool) $validated['ai_sorting'];
        $sync->setAiSorting($mailbox, $enabled);

        return back()->with('success', $enabled
            ? 'Neue E-Mails werden ab jetzt von der KI sortiert und zusammengefasst.'
            : 'Neue E-Mails werden ab jetzt nur nach Stichwörtern sortiert – ohne KI.');
    }

    public function destroy(): RedirectResponse
    {
        Gate::authorize('manage', Mailbox::class);

        // Trennen räumt auf: Zugang und abgerufene Kurzfassungen weg. Im
        // Postfach selbst ändert sich nichts.
        Mailbox::query()->delete();
        InboxMessage::query()->delete();

        return redirect()->route('mailbox.show')->with('success', 'Postfach getrennt. Die abgerufenen E-Mails wurden aus BauPilot entfernt.');
    }
}
