<?php

namespace App\Models;

use App\Enums\MailCategory;
use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Database\Factories\InboxMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Abgerufene E-Mail des Firmenpostfachs: Absender, Betreff, Kurzfassung
 * und Kategorie. Die Nachricht selbst bleibt im Postfach; der Text wird
 * nur bis zur KI-Sortierung vorgehalten.
 *
 * @property int $id
 * @property int $company_id
 * @property string $message_key
 * @property string|null $from_name
 * @property string|null $from_email
 * @property string|null $subject
 * @property string|null $preview
 * @property string|null $body
 * @property string|null $summary
 * @property MailCategory $category
 * @property string $sorted_by
 * @property bool $needs_action
 * @property bool $has_attachments
 * @property string|null $web_link
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $done_at
 * @property int|null $done_by
 * @property int|null $customer_id
 * @property int|null $supplier_id
 * @property string|null $partner_source
 * @property int|null $project_id
 * @property string|null $project_source
 * @property string|null $conversation_key
 * @property int|null $mail_rule_id
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['message_key', 'from_name', 'from_email', 'subject', 'preview', 'body', 'summary', 'category', 'sorted_by', 'needs_action', 'has_attachments', 'web_link', 'received_at', 'done_at', 'done_by', 'customer_id', 'supplier_id', 'partner_source', 'project_id', 'project_source', 'conversation_key', 'mail_rule_id'])]
#[Hidden(['body'])]
class InboxMessage extends Model
{
    /** @use HasFactory<InboxMessageFactory> */
    use BelongsToCompany, HasFactory;

    public const SORTED_BY_RULES = 'rules';

    public const SORTED_BY_AI = 'ai';

    public const SORTED_BY_USER = 'user';

    protected function casts(): array
    {
        return [
            'category' => MailCategory::class,
            'needs_action' => 'boolean',
            'has_attachments' => 'boolean',
            'received_at' => 'immutable_datetime',
            'done_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MailRule, $this> */
    public function mailRule(): BelongsTo
    {
        return $this->belongsTo(MailRule::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
