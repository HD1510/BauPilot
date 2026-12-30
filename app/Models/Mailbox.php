<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Database\Factories\MailboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Verbundenes Firmenpostfach (Microsoft 365), eines je Firma. Die Tokens
 * sind verschlüsselt gespeichert und verlassen den Server nie.
 *
 * @property int $id
 * @property int $company_id
 * @property string $provider
 * @property string $address
 * @property string|null $shared_address
 * @property bool $ai_sorting
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property CarbonImmutable|null $token_expires_at
 * @property CarbonImmutable|null $last_synced_at
 * @property string|null $last_error
 * @property int|null $connected_by
 */
#[Fillable(['provider', 'address', 'shared_address', 'ai_sorting', 'access_token', 'refresh_token', 'token_expires_at', 'last_synced_at', 'last_error', 'connected_by'])]
#[Hidden(['access_token', 'refresh_token'])]
class Mailbox extends Model
{
    /** @use HasFactory<MailboxFactory> */
    use BelongsToCompany, HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'ai_sorting' => true,
    ];

    protected function casts(): array
    {
        return [
            'ai_sorting' => 'boolean',
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * Das Postfach, dessen Posteingang gelesen wird.
     */
    public function readAddress(): string
    {
        return $this->shared_address ?? $this->address;
    }
}
