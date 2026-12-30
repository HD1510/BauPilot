<?php

namespace App\Support\Inbox;

use App\Enums\MailCategory;

/**
 * Einfache Sortierung nach Stichwörtern – die Grundstufe, die immer
 * funktioniert: ohne KI-Schlüssel, bei einer Störung und sofort nach
 * dem Abruf, bis die KI nachsortiert hat.
 */
class RuleCategorizer
{
    /**
     * Reihenfolge = Rang: die erste Kategorie mit einem Treffer gewinnt.
     *
     * @var array<string, list<string>>
     */
    private const KEYWORDS = [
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

    public function categorize(string $subject, string $text, ?string $fromEmail, bool $knownCustomer): CategorizedMail
    {
        $category = $this->category(mb_strtolower($subject), mb_strtolower($text), (string) $fromEmail, $knownCustomer);

        return new CategorizedMail($category, null, in_array($category, self::NEEDS_ACTION, true));
    }

    private function category(string $subject, string $text, string $fromEmail, bool $knownCustomer): MailCategory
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

        return $knownCustomer ? MailCategory::Customer : MailCategory::Other;
    }
}
