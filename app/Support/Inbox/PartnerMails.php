<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Project;
use App\Models\Supplier;
use Illuminate\Support\Facades\Gate;

/**
 * Die zugeordneten E-Mails eines Kunden, Lieferanten oder Projekts für
 * dessen Seite. Wer den Posteingang nicht sehen darf (Rolle
 * Baustelle), bekommt sie auch hier nicht.
 */
class PartnerMails
{
    private const LIMIT = 20;

    private const PROJECT_LIMIT = 200;

    /**
     * @return list<array<string, mixed>>|null null = keine Berechtigung
     */
    public function for(Customer|Supplier|Project $owner): ?array
    {
        if (! Gate::allows('viewAny', InboxMessage::class)) {
            return null;
        }

        $column = match (true) {
            $owner instanceof Customer => 'customer_id',
            $owner instanceof Supplier => 'supplier_id',
            default => 'project_id',
        };

        return array_values(InboxMessage::query()
            ->where($column, $owner->id)
            ->orderByDesc('received_at')
            // Beim Projekt zählt die ganze Akte, bei Partnern das Jüngste.
            ->limit($owner instanceof Project ? self::PROJECT_LIMIT : self::LIMIT)
            ->get()
            ->map(fn (InboxMessage $message): array => [
                'id' => $message->id,
                'from' => $message->from_name ?? $message->from_email,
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
