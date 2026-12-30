<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\MailPartnerLink;
use App\Models\Project;
use App\Models\Supplier;

/**
 * Zuordnung von Hand: eine E-Mail gehört zu diesem Kunden bzw.
 * Lieferanten. BauPilot merkt sich den Absender – künftige und bereits
 * abgerufene E-Mails derselben Adresse folgen der Zuordnung.
 */
class PartnerAssigner
{
    /**
     * @return int Anzahl weiterer E-Mails desselben Absenders, die mit zugeordnet wurden
     */
    public function assign(InboxMessage $message, Customer|Supplier $partner): int
    {
        $ids = [
            'customer_id' => $partner instanceof Customer ? $partner->id : null,
            'supplier_id' => $partner instanceof Supplier ? $partner->id : null,
        ];

        $message->update([...$ids, 'partner_source' => PartnerMatch::SOURCE_MANUAL]);

        $address = $message->from_email;

        if ($address === null || $address === '') {
            return 0;
        }

        MailPartnerLink::query()->updateOrCreate(['address' => $address], $ids);

        return InboxMessage::query()
            ->where('from_email', $address)
            ->whereKeyNot($message->id)
            ->where(fn ($query) => $query
                ->where('partner_source', '!=', PartnerMatch::SOURCE_MANUAL)
                ->orWhereNull('partner_source'))
            ->update([...$ids, 'partner_source' => PartnerMatch::SOURCE_ADDRESS]);
    }

    /**
     * Projekt von Hand setzen – der ganze Gesprächsverlauf folgt, und
     * spätere Antworten darin ebenso.
     *
     * @return int Anzahl weiterer E-Mails des Verlaufs, die mit zugeordnet wurden
     */
    public function assignProject(InboxMessage $message, Project $project): int
    {
        $message->update(['project_id' => $project->id, 'project_source' => ProjectMatch::SOURCE_MANUAL]);

        if ($message->conversation_key === null) {
            return 0;
        }

        return InboxMessage::query()
            ->where('conversation_key', $message->conversation_key)
            ->whereKeyNot($message->id)
            ->where(fn ($query) => $query
                ->where('project_source', '!=', ProjectMatch::SOURCE_MANUAL)
                ->orWhereNull('project_source'))
            ->update(['project_id' => $project->id, 'project_source' => ProjectMatch::SOURCE_THREAD]);
    }

    /**
     * Projekt lösen – für die E-Mail und alle des Verlaufs, die ihr
     * Projekt nur über den Verlauf bekommen haben.
     */
    public function clearProject(InboxMessage $message): void
    {
        $projectId = $message->project_id;
        $cleared = ['project_id' => null, 'project_source' => null];

        $message->update($cleared);

        if ($projectId === null || $message->conversation_key === null) {
            return;
        }

        InboxMessage::query()
            ->where('conversation_key', $message->conversation_key)
            ->where('project_id', $projectId)
            ->where('project_source', ProjectMatch::SOURCE_THREAD)
            ->update($cleared);
    }

    /**
     * Zuordnung lösen: der gemerkte Absender wird vergessen, und alle
     * E-Mails dieser Adresse verlieren die Zuordnung zu diesem Partner.
     */
    public function clear(InboxMessage $message): void
    {
        $customerId = $message->customer_id;
        $supplierId = $message->supplier_id;
        $address = $message->from_email;

        $cleared = ['customer_id' => null, 'supplier_id' => null, 'partner_source' => null];
        $message->update($cleared);

        if ($address === null || $address === '' || ($customerId === null && $supplierId === null)) {
            return;
        }

        MailPartnerLink::query()->where('address', $address)->delete();

        InboxMessage::query()
            ->where('from_email', $address)
            ->when($customerId !== null, fn ($query) => $query->where('customer_id', $customerId))
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->update($cleared);
    }
}
