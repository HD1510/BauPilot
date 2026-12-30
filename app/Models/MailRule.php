<?php

namespace App\Models;

use App\Enums\MailCategory;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\MailRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Eigene Sortier-Regel einer Firma: enthält der Absender bzw. Betreff
 * oder Text das Muster, gehört die E-Mail in die Kategorie.
 *
 * @property int $id
 * @property int $company_id
 * @property string $kind
 * @property string $pattern
 * @property MailCategory $category
 * @property int|null $created_by
 */
#[Fillable(['kind', 'pattern', 'category', 'created_by'])]
class MailRule extends Model
{
    /** @use HasFactory<MailRuleFactory> */
    use BelongsToCompany, HasFactory;

    public const KIND_SENDER = 'sender';

    public const KIND_KEYWORD = 'keyword';

    public const KINDS = [self::KIND_SENDER, self::KIND_KEYWORD];

    protected function casts(): array
    {
        return [
            'category' => MailCategory::class,
        ];
    }

    /**
     * Regeln der aktiven Firma in der Reihenfolge, in der sie greifen:
     * Absender vor Wörtern, das genauere (längere) Muster zuerst.
     *
     * @return list<self>
     */
    public static function prioritized(): array
    {
        $rules = array_values(self::query()->get()->all());

        usort($rules, fn (self $a, self $b): int => [$a->kind !== self::KIND_SENDER, -mb_strlen($a->pattern), $a->id]
            <=> [$b->kind !== self::KIND_SENDER, -mb_strlen($b->pattern), $b->id]);

        return $rules;
    }

    /**
     * Muster so ablegen, wie verglichen wird: klein, ohne Rand-Leerzeichen.
     */
    public static function normalize(string $pattern): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $pattern)));
    }

    /**
     * Absender-Regeln prüfen Adresse und Namen, Wort-Regeln Betreff und Text.
     */
    public function matches(string $subject, string $text, ?string $fromEmail, ?string $fromName = null): bool
    {
        if ($this->kind === self::KIND_SENDER) {
            return str_contains(mb_strtolower((string) $fromEmail), $this->pattern)
                || str_contains(mb_strtolower((string) $fromName), $this->pattern);
        }

        return str_contains(mb_strtolower($subject), $this->pattern)
            || str_contains(mb_strtolower($text), $this->pattern);
    }
}
