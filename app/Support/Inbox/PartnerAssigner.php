<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\MailPartnerLink;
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
