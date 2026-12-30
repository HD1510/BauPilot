<?php

namespace App\Support\Inbox;

use App\Enums\MailCategory;
use App\Models\MailRule;

/**
 * Einfache Sortierung nach Stichwörtern – die Grundstufe, die immer
 * funktioniert: ohne KI-Schlüssel, bei einer Störung und sofort nach
 * dem Abruf, bis die KI nachsortiert hat.
 */
class RuleCategorizer
{
    /**
     * Eingebaute Stichwörter. Reihenfolge = Rang: die erste Kategorie mit
     * einem Treffer gewinnt. Eigene Regeln der Firma gehen immer vor.
     *
     * @var array<string, list<string>>
     */
    public const KEYWORDS = [
        'payment' => ['mahnung', 'zahlungserinnerung', 'zahlungsavis', 'überfällig', 'ueberfaellig', 'offener betrag', 'offene posten'],
        'application' => ['bewerbung', 'lebenslauf', 'krankmeldung', 'krankenstand', 'arbeitsunfähig'],
        'authority' => ['finanzamt', 'finanzonline', 'gesundheitskasse', 'ögk', 'buak', 'sozialversicherung', 'bezirkshauptmannschaft', 'magistrat', 'gemeindeamt', 'bescheid', 'polizze', 'versicherung', 'wirtschaftskammer', 'wko', 'steuerberat'],
        'advertising' => ['newsletter', 'abmelden', 'abbestellen', 'unsubscribe', 'webinar', 'gewinnspiel', 'rabattcode', 'sonderaktion'],
        'inquiry' => ['anfrage', 'bitte um angebot', 'bitte um ein angebot', 'kostenvoranschlag', 'besichtigung', 'angebot erbeten', 'unverbindliches angebot'],
        'invoice' => ['rechnung', 'gutschrift', 'invoice', 'faktura'],
        'offer' => ['angebot', 'preisliste', 'auftragsbestätigung', 'offert', 'preisanpassung'],
        'appointment' => ['termin', 'einladung', 'besprechung', 'lieferung', 'lieferavis', 'zustellung', 'abholbereit', 'baubesprechung'],
    ];

    private const ADVERTISING_SENDERS = ['newsletter@', 'news@', 'marketing@', 'mailing@', 'werbung@'];

    private const NEEDS_ACTION = [MailCategory::Inquiry, MailCategory::Customer, MailCategory::Payment];

    /**
     * @param  list<MailRule>  $rules  eigene Regeln der Firma, in Rangfolge
     */
    public function categorize(
        string $subject,
        string $text,
        ?string $fromEmail,
        bool $knownCustomer,
        array $rules = [],
        ?string $fromName = null,
        bool $knownSupplier = false,
    ): CategorizedMail {
        $rule = $this->matchingRule($rules, $subject, $text, $fromEmail, $fromName);
        $category = $rule !== null
            ? $rule->category
            : $this->category(mb_strtolower($subject), mb_strtolower($text), (string) $fromEmail, $knownCustomer, $knownSupplier);

        return new CategorizedMail($category, null, $this->needsAction($category), $rule?->id);
    }

    /**
     * Ohne KI gilt pauschal: Anfragen, Kundennachrichten und Mahnungen
     * brauchen jemanden, der etwas tut.
     */
    public function needsAction(MailCategory $category): bool
    {
        return in_array($category, self::NEEDS_ACTION, true);
    }

    /**
     * @param  list<MailRule>  $rules
     */
    public function matchingRule(array $rules, string $subject, string $text, ?string $fromEmail, ?string $fromName = null): ?MailRule
    {
        foreach ($rules as $rule) {
            if ($rule->matches($subject, $text, $fromEmail, $fromName)) {
                return $rule;
            }
        }

        return null;
    }

    private function category(string $subject, string $text, string $fromEmail, bool $knownCustomer, bool $knownSupplier): MailCategory
    {
        foreach (self::ADVERTISING_SENDERS as $prefix) {
            if (str_starts_with($fromEmail, $prefix)) {
                return MailCategory::Advertising;
            }
        }

        // Der Betreff sagt am meisten – erst danach zählt der Text.
        foreach ([$subject, $text] as $haystack) {
            foreach (self::KEYWORDS as $category => $keywords) {
                foreach ($keywords as $keyword) {
                    if (str_contains($haystack, $keyword)) {
                        return MailCategory::from($category);
                    }
                }
            }
        }

        // Ohne Stichwort entscheidet, wer schreibt: bekannter Kunde oder Lieferant.
        return match (true) {
            $knownCustomer => MailCategory::Customer,
            $knownSupplier => MailCategory::Offer,
            default => MailCategory::Other,
        };
    }
}
