<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Supplier;
use Illuminate\Support\Facades\Gate;

/**
 * Die zuletzt abgerufenen E-Mails eines Kunden bzw. Lieferanten für
 * dessen Stammdatenseite. Wer den Posteingang nicht sehen darf (Rolle
 * Baustelle), bekommt sie auch hier nicht.
 */
class PartnerMails
{
    private const LIMIT = 20;

    /**
     * @return list<array<string, mixed>>|null null = keine Berechtigung
     */
    public function for(Customer|Supplier $partner): ?array
    {
        if (! Gate::allows('viewAny', InboxMessage::class)) {
            return null;
        }

        return array_values(InboxMessage::query()
            ->where($partner instanceof Customer ? 'customer_id' : 'supplier_id', $partner->id)
            ->orderByDesc('received_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (InboxMessage $message): array => [
                'id' => $message->id,
                'subject' => $message->subject,
                'summary' => $message->summary ?? $message->preview,
                'category' => $message->category->label(),
                'received_at' => $message->received_at->toIso8601String(),
                'done' => $message->done_at !== null,
                'web_link' => $message->web_link,
            ])
            ->all());
    }
}
