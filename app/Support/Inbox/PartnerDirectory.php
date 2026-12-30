<?php

namespace App\Support\Inbox;

use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\MailPartnerLink;
use App\Models\Supplier;
use App\Support\Duplicates\NameNormalizer;

/**
 * Ordnet Absender den Kunden und Lieferanten der aktiven Firma zu. Wird
 * je Abruf einmal geladen. Geprüft wird in dieser Reihenfolge – der
 * sicherste Hinweis zuerst:
 *
 * 1. Adresse: von Hand gemerkte Absender, dann E-Mail-Adressen aus den
 *    Stammdaten (Kunde, Ansprechpersonen, Lieferant, auch in Notizen).
 * 2. Domain: dieselbe Firmen-Domain wie eine bekannte Adresse – nur bei
 *    Firmen (Lieferanten, Kunden mit UID), nie bei Freemail-Anbietern
 *    und nur, wenn die Domain eindeutig zu einem Partner gehört.
 * 3. Name: der angezeigte Absendername entspricht dem Partnernamen.
 *
 * Ist ein Hinweis nicht eindeutig, wird nicht zugeordnet – lieber keine
 * als eine falsche Zuordnung.
 */
class PartnerDirectory
{
    // Adressen bei diesen Anbietern sagen nichts über die Firma aus.
    private const PUBLIC_DOMAINS = [
        'gmail.com', 'googlemail.com', 'gmx.at', 'gmx.net', 'gmx.de', 'gmx.ch', 'gmx.com', 'web.de',
        'outlook.com', 'outlook.at', 'outlook.de', 'hotmail.com', 'hotmail.de', 'hotmail.at', 'live.com',
        'live.at', 'live.de', 'msn.com', 'yahoo.com', 'yahoo.de', 'yahoo.at', 'icloud.com', 'me.com',
        'mac.com', 'aol.com', 'mail.com', 'proton.me', 'protonmail.com', 'posteo.de', 'posteo.at',
        'mailbox.org', 't-online.de', 'freenet.de', 'bluewin.ch', 'aon.at', 'a1.net', 'chello.at',
        'kabsi.at', 'kabelplus.at', 'liwest.at', 'drei.at', 'inode.at', 'utanet.at', 'tele2.at',
        'sbg.at', 'tirol.com', 'vol.at', 'cable.vol.at', 'speed.at', 'magenta.at', 'upc.at',
    ];

    // Einzelne kurze Namen („Huber") stecken in zu vielen Absendern.
    private const MIN_CONTAINED_NAME = 8;

    /** @var array<string, array{0: string, 1: int}> Adresse → Partner */
    private array $addresses = [];

    /** @var array<string, array{0: string, 1: int}|null> Domain → Partner, null = mehrdeutig */
    private array $domains = [];

    /** @var list<array{0: string, 1: string, 2: array{0: string, 1: int}}> bereinigter Name, Wortmenge, Partner */
    private array $names = [];

    /** @var array<string, string> „customer:12" → Name */
    private array $labels = [];

    public static function load(): self
    {
        $directory = new self;

        // Kunden mit UID sind Firmen – nur bei ihnen zählt die Domain.
        $companies = [];

        foreach (Customer::query()->get(['id', 'name', 'normalized_name', 'email', 'vat_id', 'notes']) as $customer) {
            $companies[$customer->id] = trim((string) $customer->vat_id) !== '';
            $directory->addPartner(PartnerMatch::KIND_CUSTOMER, $customer->id, $customer->name, $customer->normalized_name);
            $directory->addAddresses(PartnerMatch::KIND_CUSTOMER, $customer->id, [$customer->email, ...self::addressesIn($customer->notes)], $companies[$customer->id]);
        }

        foreach (CustomerContact::query()->whereNotNull('email')->get(['customer_id', 'email']) as $contact) {
            // Ansprechpersonen archivierter Kunden bleiben außen vor.
            if (array_key_exists($contact->customer_id, $companies)) {
                $directory->addAddresses(PartnerMatch::KIND_CUSTOMER, $contact->customer_id, [$contact->email], $companies[$contact->customer_id]);
            }
        }

        foreach (Supplier::query()->where('active', true)->get(['id', 'name', 'normalized_name', 'email', 'notes']) as $supplier) {
            $directory->addPartner(PartnerMatch::KIND_SUPPLIER, $supplier->id, $supplier->name, $supplier->normalized_name);
            $directory->addAddresses(PartnerMatch::KIND_SUPPLIER, $supplier->id, [$supplier->email, ...self::addressesIn($supplier->notes)], true);
        }

        // Von Hand Gemerktes zuletzt: es überschreibt die Stammdaten.
        foreach (MailPartnerLink::query()->get() as $link) {
            [$kind, $id] = $link->customer_id !== null
                ? [PartnerMatch::KIND_CUSTOMER, $link->customer_id]
                : [PartnerMatch::KIND_SUPPLIER, (int) $link->supplier_id];

            if (isset($directory->labels["{$kind}:{$id}"])) {
                $directory->addresses[self::clean($link->address)] = [$kind, $id];
            }
        }

        return $directory;
    }

    public function match(?string $fromEmail, ?string $fromName): ?PartnerMatch
    {
        $address = self::clean($fromEmail);

        if ($address !== '' && isset($this->addresses[$address])) {
            return $this->result($this->addresses[$address], PartnerMatch::SOURCE_ADDRESS);
        }

        $domain = self::domain($address);

        if ($domain !== '' && isset($this->domains[$domain])) {
            return $this->result($this->domains[$domain], PartnerMatch::SOURCE_DOMAIN);
        }

        $partner = $this->byName((string) $fromName);

        return $partner === null ? null : $this->result($partner, PartnerMatch::SOURCE_NAME);
    }

    /**
     * Firmennamen ohne Rechtsform („Baustoffe Berger GmbH" → „baustoffe
     * berger") – so schreibt sich derselbe Absender oft selbst.
     */
    public static function plainName(string $name): string
    {
        $value = ' '.NameNormalizer::normalize($name).' ';
        $value = (string) preg_replace('/ (ges ?m ?b ?h|gesellschaft m ?b ?h|gmbh|mbh|co|kg|og|ag|keg|ohg|e ?u|ug|ltd|inc)(?= )/', ' ', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * @return list<string>
     */
    public static function addressesIn(?string $text): array
    {
        if ($text === null || $text === '') {
            return [];
        }

        preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $text, $found);

        return $found[0];
    }

    private function addPartner(string $kind, int $id, string $name, string $normalized): void
    {
        $this->labels["{$kind}:{$id}"] = $name;

        $plain = self::plainName($normalized);

        if ($plain !== '') {
            $this->names[] = [$plain, self::wordSet($plain), [$kind, $id]];
        }
    }

    /**
     * @param  array<int, string|null>  $addresses
     */
    private function addAddresses(string $kind, int $id, array $addresses, bool $isCompany): void
    {
        foreach ($addresses as $raw) {
            $address = self::clean($raw);

            if ($address === '' || ! str_contains($address, '@')) {
                continue;
            }

            // Dieselbe Adresse bei zwei Partnern: der zuerst Geladene bleibt.
            $this->addresses[$address] ??= [$kind, $id];

            $domain = self::domain($address);

            if (! $isCompany || $domain === '' || in_array($domain, self::PUBLIC_DOMAINS, true)) {
                continue;
            }

            // Gehört die Domain zu zwei verschiedenen Partnern, sagt sie nichts mehr aus.
            $this->domains[$domain] = array_key_exists($domain, $this->domains) && $this->domains[$domain] !== [$kind, $id]
                ? null
                : [$kind, $id];
        }
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function byName(string $fromName): ?array
    {
        $sender = self::plainName($fromName);

        if ($sender === '') {
            return null;
        }

        $senderWords = self::wordSet($sender);
        $padded = " {$sender} ";
        $best = null;
        $bestLength = 0;
        $ambiguous = false;

        foreach ($this->names as [$plain, $words, $partner]) {
            // Gleiche Wörter in beliebiger Reihenfolge („Huber Maria" =
            // „Maria Huber") oder der ganze Partnername im Absender.
            $hit = $words === $senderWords
                || (strlen($plain) >= self::MIN_CONTAINED_NAME && str_contains($padded, " {$plain} "));

            if (! $hit || strlen($plain) < $bestLength) {
                continue;
            }

            $ambiguous = strlen($plain) === $bestLength && $best !== $partner;
            $best = $partner;
            $bestLength = strlen($plain);
        }

        return $ambiguous ? null : $best;
    }

    /**
     * @param  array{0: string, 1: int}  $partner
     */
    private function result(array $partner, string $source): PartnerMatch
    {
        [$kind, $id] = $partner;

        return new PartnerMatch($kind, $id, $this->labels["{$kind}:{$id}"] ?? '', $source);
    }

    private static function wordSet(string $plain): string
    {
        $words = explode(' ', $plain);
        sort($words);

        return implode(' ', $words);
    }

    private static function clean(?string $address): string
    {
        return mb_strtolower(trim((string) $address));
    }

    private static function domain(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : substr($address, $at + 1);
    }
}
