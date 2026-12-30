<?php

namespace App\Enums;

/**
 * Kategorien für abgerufene E-Mails. Die Reihenfolge der Fälle ist die
 * Reihenfolge auf der Startseite: was Geld bringt oder kostet zuerst,
 * Werbung zuletzt.
 */
enum MailCategory: string
{
    case Inquiry = 'inquiry';
    case Customer = 'customer';
    case Offer = 'offer';
    case Invoice = 'invoice';
    case Payment = 'payment';
    case Appointment = 'appointment';
    case Authority = 'authority';
    case Application = 'application';
    case Other = 'other';
    case Advertising = 'advertising';

    public function label(): string
    {
        return match ($this) {
            self::Inquiry => 'Kundenanfragen',
            self::Customer => 'Kunden & Projekte',
            self::Offer => 'Angebote & Lieferanten',
            self::Invoice => 'Rechnungen',
            self::Payment => 'Mahnungen & Zahlungen',
            self::Appointment => 'Termine & Lieferungen',
            self::Authority => 'Behörde, Bank & Versicherung',
            self::Application => 'Bewerbungen & Personal',
            self::Other => 'Sonstiges',
            self::Advertising => 'Werbung & Newsletter',
        };
    }

    /**
     * Abgrenzung für die KI-Sortierung.
     */
    public function description(): string
    {
        return match ($this) {
            self::Inquiry => 'Neue Anfrage eines (möglichen) Kunden: Bitte um Angebot, Besichtigung, Rückruf oder Auftragserteilung.',
            self::Customer => 'Nachricht eines Kunden, Architekten oder Bauherrn zu einem laufenden Bauvorhaben: Rückfragen, Änderungswünsche, Reklamationen, Freigaben.',
            self::Offer => 'Angebote, Preislisten, Auftragsbestätigungen und Rückfragen von Lieferanten und Subunternehmern.',
            self::Invoice => 'Eingehende Rechnungen und Gutschriften (meist mit PDF im Anhang).',
            self::Payment => 'Mahnungen, Zahlungserinnerungen, Zahlungsavis, Kontobewegungen.',
            self::Appointment => 'Terminvorschläge, Einladungen, Terminbestätigungen, Lieferankündigungen und Abholhinweise.',
            self::Authority => 'Behörde, Gemeinde, Finanzamt, Sozialversicherung, Bank, Versicherung, Steuerberatung, Kammer.',
            self::Application => 'Bewerbungen, Krankmeldungen und sonstige Personalangelegenheiten.',
            self::Other => 'Alles, was in keine andere Kategorie passt.',
            self::Advertising => 'Werbung, Newsletter, Produktinformationen, automatische Benachrichtigungen ohne Handlungsbedarf.',
        };
    }
}
