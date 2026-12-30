<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\MailRule;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Holt neue E-Mails aus dem verbundenen Postfach und sortiert sie. Läuft
 * immer im Kontext einer Firma (CompanyContext): der Aufrufer setzt ihn.
 *
 * Zwei Schritte: fetch() speichert die neuen Nachrichten sofort mit der
 * Stichwort-Sortierung, categorizePending() lässt die KI nachsortieren
 * und leert danach den vorgehaltenen Nachrichtentext.
 */
class InboxSync
{
    // Beim allerersten Abruf: so weit zurück.
    public const FIRST_FETCH_DAYS = 3;

    // Älteres wird aus der App entfernt – das Postfach bleibt unberührt.
    public const KEEP_DAYS = 30;

    public const MAX_PER_RUN = 150;

    // Unsortierter Nachrichtentext wird höchstens so lange vorgehalten.
    private const BODY_KEEP_DAYS = 2;

    public function __construct(
        private readonly MicrosoftOAuth $oauth,
        private readonly MicrosoftGraph $graph,
        private readonly MailCategorizer $ai,
        private readonly RuleCategorizer $rules,
    ) {}

    /**
     * @return int Anzahl neu gespeicherter Nachrichten
     */
    public function fetch(Mailbox $mailbox): int
    {
        $startedAt = CarbonImmutable::now();

        try {
            // Zehn Minuten Überlappung: was während des letzten Laufs
            // eintraf, geht nicht verloren; Doppelte fängt der Schlüssel ab.
            $since = $mailbox->last_synced_at?->subMinutes(10) ?? $startedAt->subDays(self::FIRST_FETCH_DAYS);

            $mails = $this->graph->inboxMessages(
                $this->accessToken($mailbox),
                $mailbox->shared_address,
                $since,
                self::MAX_PER_RUN,
            );
        } catch (MailboxException $e) {
            $mailbox->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }

        $created = $this->store($mails, $this->usesAi($mailbox));

        $mailbox->update(['last_synced_at' => $startedAt, 'last_error' => null]);
        $this->prune($startedAt);

        return $created;
    }

    /**
     * Lässt die KI alle noch nicht sortierten Nachrichten einordnen.
     *
     * @return int Anzahl sortierter Nachrichten
     */
    public function categorizePending(int $limit = self::MAX_PER_RUN): int
    {
        if (! $this->usesAi(Mailbox::query()->first())) {
            return 0;
        }

        $pending = InboxMessage::query()
            ->with('customer:id,name')
            ->where('sorted_by', InboxMessage::SORTED_BY_RULES)
            ->whereNotNull('body')
            ->orderByDesc('received_at')
            ->limit($limit)
            ->get();

        $sorted = 0;

        foreach ($pending->chunk(MailCategorizer::CHUNK) as $chunk) {
            $input = [];

            foreach ($chunk as $message) {
                $input[$message->id] = [
                    'from' => trim(($message->from_name ?? '').' <'.($message->from_email ?? 'unbekannt').'>'),
                    'subject' => (string) $message->subject,
                    'text' => (string) $message->body,
                    'attachments' => $message->has_attachments,
                    'customer' => $message->customer?->name,
                ];
            }

            try {
                $results = $this->ai->categorize($input);
            } catch (Throwable $e) {
                // Die Stichwort-Sortierung bleibt stehen; der nächste Lauf
                // versucht es erneut.
                report($e);

                break;
            }

            foreach ($chunk as $message) {
                $result = $results[$message->id] ?? null;

                if ($result === null) {
                    continue;
                }

                $message->update([
                    // Eine eigene Regel der Firma bestimmt die Kategorie
                    // verbindlich – die KI liefert dann nur die Kurzfassung.
                    'category' => $message->mail_rule_id !== null ? $message->category : $result->category,
                    'summary' => $result->summary,
                    'needs_action' => $result->needsAction,
                    'sorted_by' => InboxMessage::SORTED_BY_AI,
                    'body' => null,
                ]);
                $sorted++;
            }
        }

        return $sorted;
    }

    /**
     * Wie viele Nachrichten noch auf die KI-Sortierung warten.
     */
    public function pendingCount(): int
    {
        if (! $this->usesAi(Mailbox::query()->first())) {
            return 0;
        }

        return InboxMessage::query()
            ->where('sorted_by', InboxMessage::SORTED_BY_RULES)
            ->whereNotNull('body')
            ->count();
    }

    /**
     * Wendet die eigenen Regeln auf die offenen E-Mails an – nach dem
     * Anlegen einer Regel, damit sie sofort sichtbar wirkt. Erledigte und
     * von Hand korrigierte E-Mails bleiben, wie sie sind.
     *
     * @return int Anzahl neu eingeordneter E-Mails
     */
    public function applyRules(): int
    {
        $rules = MailRule::prioritized();

        if ($rules === []) {
            return 0;
        }

        $open = InboxMessage::query()
            ->whereNull('done_at')
            ->where('sorted_by', '!=', InboxMessage::SORTED_BY_USER)
            ->get();

        $changed = 0;

        foreach ($open as $message) {
            $rule = $this->rules->matchingRule($rules, (string) $message->subject, (string) $message->preview, $message->from_email, $message->from_name);

            if ($rule === null || ($message->mail_rule_id === $rule->id && $message->category === $rule->category)) {
                continue;
            }

            $moved = $message->category !== $rule->category;

            $message->update([
                'category' => $rule->category,
                'mail_rule_id' => $rule->id,
                // Die Einschätzung der KI bleibt; ohne KI gilt die Pauschale.
                'needs_action' => $message->sorted_by === InboxMessage::SORTED_BY_AI
                    ? $message->needs_action
                    : $this->rules->needsAction($rule->category),
            ]);

            if ($moved) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Sortiert die KI mit? Nur wenn sie am Server eingerichtet ist und
     * die Firma sie am Postfach nicht abgeschaltet hat.
     */
    public function usesAi(?Mailbox $mailbox): bool
    {
        return $mailbox !== null && $mailbox->ai_sorting && $this->ai->enabled();
    }

    /**
     * Schaltet die Sortierung des Postfachs um. Ohne KI wird kein
     * Nachrichtentext mehr vorgehalten – auch kein bereits wartender.
     */
    public function setAiSorting(Mailbox $mailbox, bool $enabled): void
    {
        $mailbox->update(['ai_sorting' => $enabled]);

        if (! $enabled) {
            InboxMessage::query()->whereNotNull('body')->update(['body' => null]);
        }
    }

    /**
     * @param  list<IncomingMail>  $mails
     */
    private function store(array $mails, bool $keepBody): int
    {
        if ($mails === []) {
            return 0;
        }

        $known = InboxMessage::query()
            ->whereIn('message_key', array_map(fn (IncomingMail $mail): string => $mail->key, $mails))
            ->pluck('message_key')
            ->flip();

        $customers = $this->customersByEmail();
        $rules = MailRule::prioritized();
        $created = 0;

        foreach ($mails as $mail) {
            if ($known->has($mail->key)) {
                continue;
            }

            $customerId = $mail->fromEmail === null ? null : ($customers[$mail->fromEmail] ?? null);
            $sorted = $this->rules->categorize($mail->subject, $mail->preview, $mail->fromEmail, $customerId !== null, $rules, $mail->fromName);

            // firstOrCreate: läuft der Morgenabruf gleichzeitig mit einem
            // Klick auf „Jetzt abrufen", entsteht trotzdem kein Doppelter.
            $message = InboxMessage::query()->firstOrCreate(['message_key' => $mail->key], [
                'from_name' => self::limit($mail->fromName),
                'from_email' => self::limit($mail->fromEmail),
                'subject' => self::limit($mail->subject),
                'preview' => $mail->preview,
                'body' => $keepBody ? $mail->body : null,
                'category' => $sorted->category,
                'sorted_by' => InboxMessage::SORTED_BY_RULES,
                'needs_action' => $sorted->needsAction,
                'has_attachments' => $mail->hasAttachments,
                'web_link' => $mail->webLink,
                'received_at' => $mail->receivedAt,
                'customer_id' => $customerId,
                'mail_rule_id' => $sorted->ruleId,
            ]);

            if ($message->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    /**
     * Absender-Adressen aus den Stammdaten: Kunde und Ansprechpersonen.
     *
     * @return array<string, int>
     */
    private function customersByEmail(): array
    {
        $map = [];

        foreach (CustomerContact::query()->whereNotNull('email')->get(['customer_id', 'email']) as $contact) {
            $map[mb_strtolower(trim((string) $contact->email))] = $contact->customer_id;
        }

        foreach (Customer::query()->whereNotNull('email')->get(['id', 'email']) as $customer) {
            $map[mb_strtolower(trim((string) $customer->email))] = $customer->id;
        }

        unset($map['']);

        return $map;
    }

    private function accessToken(Mailbox $mailbox): string
    {
        $accessToken = $mailbox->access_token;

        if ($accessToken !== null && $mailbox->token_expires_at?->gt(CarbonImmutable::now()->addMinutes(2))) {
            return $accessToken;
        }

        if ($mailbox->refresh_token === null) {
            throw new MailboxException('Die Verbindung zum Postfach ist abgelaufen. Bitte das Postfach neu verbinden.', needsReconnect: true);
        }

        $tokens = $this->oauth->refresh($mailbox->refresh_token);

        // Microsoft gibt bei jeder Erneuerung ein neues Refresh-Token aus;
        // das alte wird verworfen.
        $mailbox->update([
            'access_token' => $tokens->accessToken,
            'refresh_token' => $tokens->refreshToken ?? $mailbox->refresh_token,
            'token_expires_at' => $tokens->expiresAt,
        ]);

        return $tokens->accessToken;
    }

    private function prune(CarbonImmutable $now): void
    {
        InboxMessage::query()->where('received_at', '<', $now->subDays(self::KEEP_DAYS))->delete();

        InboxMessage::query()
            ->whereNotNull('body')
            ->where('received_at', '<', $now->subDays(self::BODY_KEEP_DAYS))
            ->update(['body' => null]);
    }

    private static function limit(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 255);
    }
}
