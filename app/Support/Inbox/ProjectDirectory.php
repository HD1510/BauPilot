<?php

namespace App\Support\Inbox;

use App\Enums\MailCategory;
use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Support\Duplicates\NameNormalizer;
use App\Support\Tenancy\CompanyContext;

/**
 * Ordnet E-Mails den laufenden Projekten der aktiven Firma zu (offen
 * und aktiv). Wird je Abruf einmal geladen.
 *
 * Sicher ist: die Baustellenadresse (Straße und Hausnummer) oder der
 * ganze Projekttitel steht in Betreff oder Text. Eine Vermutung ist:
 * der Absender ist ein Kunde mit genau einem laufenden Projekt – oder
 * mit mehreren, von denen nur eines zu den Wörtern der E-Mail passt.
 * Ist es nicht eindeutig, wird nicht zugeordnet.
 */
class ProjectDirectory
{
    // Mehr Projekte gehen nicht in die Anfrage an die KI.
    public const AI_LIMIT = 150;

    // Kürzere Titel („Dach") stehen in zu vielen E-Mails.
    private const MIN_TITLE = 10;

    // Neue Anfragen, Werbung und Bewerbungen gehören nicht automatisch
    // zum laufenden Projekt des Absenders.
    private const NOT_PROJECT_RELATED = [MailCategory::Inquiry, MailCategory::Advertising, MailCategory::Application];

    /** @var list<array{id: int, title: string, customer_id: int, customer: string|null, address: string|null, plain_title: string, street: string|null, words: list<string>}> */
    private array $projects = [];

    public static function load(): self
    {
        $directory = new self;

        $projects = Project::query()
            ->whereIn('status', [ProjectStatus::Open->value, ProjectStatus::Active->value])
            ->with('customer:id,name')
            ->orderByDesc('id')
            ->get(['id', 'title', 'site_address', 'customer_id']);

        // Die eigene Firmenadresse steht in jeder zitierten Signatur – ein
        // Projekt am Firmensitz wird deshalb nicht an der Adresse erkannt.
        $ownStreet = self::street(app(CompanyContext::class)->current()?->address);

        foreach ($projects as $project) {
            $title = self::plain($project->title);
            $street = self::street($project->site_address);
            $street = $street === $ownStreet ? null : $street;

            $directory->projects[] = [
                'id' => $project->id,
                'title' => $project->title,
                'customer_id' => $project->customer_id,
                'customer' => $project->customer?->name,
                'address' => $project->site_address,
                'plain_title' => $title,
                'street' => $street,
                'words' => self::words($title.' '.self::plain((string) $project->site_address)),
            ];
        }

        return $directory;
    }

    /**
     * Sicherer Treffer: Baustellenadresse oder ganzer Titel im Text.
     */
    public function inText(string $subject, string $text): ?ProjectMatch
    {
        $haystack = ' '.self::plain($subject.' '.$text).' ';
        $best = null;
        $bestLength = 0;
        $ambiguous = false;

        foreach ($this->projects as $project) {
            $length = max(
                $this->titleHit($project['plain_title'], $haystack),
                $this->streetHit($project['street'], $haystack),
            );

            if ($length === 0 || $length < $bestLength) {
                continue;
            }

            // Zwei Projekte an derselben Adresse: nicht entscheidbar.
            $ambiguous = $length === $bestLength;
            $best = $project['id'];
            $bestLength = $length;
        }

        return $best === null || $ambiguous ? null : new ProjectMatch($best, ProjectMatch::SOURCE_TEXT);
    }

    /**
     * Vermutung über den Kunden: sein einziges laufendes Projekt – oder
     * von mehreren jenes, zu dem die Wörter der E-Mail am besten passen.
     */
    public function forCustomer(?int $customerId, string $subject, string $text, MailCategory $category): ?ProjectMatch
    {
        if ($customerId === null || in_array($category, self::NOT_PROJECT_RELATED, true)) {
            return null;
        }

        $own = array_values(array_filter($this->projects, fn (array $project): bool => $project['customer_id'] === $customerId));

        if (count($own) === 1) {
            return new ProjectMatch($own[0]['id'], ProjectMatch::SOURCE_CUSTOMER);
        }

        $mail = array_flip(self::words(self::plain($subject.' '.$text)));
        $best = null;
        $bestScore = 0;
        $ambiguous = false;

        foreach ($own as $project) {
            $score = count(array_filter($project['words'], fn (string $word): bool => isset($mail[$word])));

            if ($score === 0 || $score < $bestScore) {
                continue;
            }

            $ambiguous = $score === $bestScore;
            $best = $project['id'];
            $bestScore = $score;
        }

        return $best === null || $ambiguous ? null : new ProjectMatch($best, ProjectMatch::SOURCE_CUSTOMER);
    }

    /**
     * Die laufenden Projekte für die KI: sie darf nur aus dieser Liste wählen.
     *
     * @return array<int, array{title: string, customer: string|null, address: string|null}>
     */
    public function forAi(): array
    {
        $list = [];

        foreach (array_slice($this->projects, 0, self::AI_LIMIT) as $project) {
            $list[$project['id']] = [
                'title' => $project['title'],
                'customer' => $project['customer'],
                'address' => $project['address'] === null ? null : trim((string) preg_replace('/\s+/', ' ', $project['address'])),
            ];
        }

        return $list;
    }

    /**
     * Vergleichsform: klein, ohne Satzzeichen, „Hauptstraße"/„Hauptstr."
     * gleichgeschrieben.
     */
    public static function plain(string $value): string
    {
        $value = NameNormalizer::normalize($value);

        return trim((string) preg_replace('/ ?(strasse|str)(?= |$)/', 'str', $value));
    }

    /**
     * Straße und Hausnummer aus der Baustellenadresse („Hauptstraße 12,
     * 4020 Linz" → „hauptstr 12"). Ohne Hausnummer zu ungenau.
     */
    public static function street(?string $address): ?string
    {
        foreach (preg_split('/[,;\n]+/', (string) $address) ?: [] as $part) {
            $plain = self::plain($part);

            // „4020 Linz" ist keine Straße.
            if (preg_match('/^([a-z][a-z ]*?) ?(\d+[a-z]?)(?: |$)/', $plain, $found) === 1 && strlen($found[1]) >= 4) {
                return trim($found[1]).' '.$found[2];
            }
        }

        return null;
    }

    private function titleHit(string $title, string $haystack): int
    {
        if (strlen($title) < self::MIN_TITLE || ! str_contains($title, ' ')) {
            return 0;
        }

        return str_contains($haystack, " {$title} ") ? strlen($title) : 0;
    }

    private function streetHit(?string $street, string $haystack): int
    {
        if ($street === null) {
            return 0;
        }

        // Hausnummer 12 darf nicht in 120 oder 12a aufgehen.
        return preg_match('/ '.preg_quote($street, '/').'(?![0-9a-z])/', $haystack) === 1 ? strlen($street) : 0;
    }

    /**
     * @return list<string>
     */
    private static function words(string $plain): array
    {
        return array_values(array_unique(array_filter(
            explode(' ', $plain),
            fn (string $word): bool => strlen($word) >= 4 && ! ctype_digit($word),
        )));
    }
}
