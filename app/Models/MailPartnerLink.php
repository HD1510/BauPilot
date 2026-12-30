<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Gemerkter Absender: diese Adresse gehört zu diesem Kunden bzw.
 * Lieferanten. Entsteht, wenn jemand eine E-Mail von Hand zuordnet.
 *
 * @property int $id
 * @property int $company_id
 * @property string $address
 * @property int|null $customer_id
 * @property int|null $supplier_id
 */
#[Fillable(['address', 'customer_id', 'supplier_id'])]
class MailPartnerLink extends Model
{
    use BelongsToCompany;
}
