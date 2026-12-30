<?php

namespace App\Support\Inbox;

use App\Enums\MailCategory;

final readonly class CategorizedMail
{
    public function __construct(
        public MailCategory $category,
        public ?string $summary,
        public bool $needsAction,
        // Eigene Regel der Firma, die die Kategorie bestimmt hat.
        public ?int $ruleId = null,
        // Von der KI erkanntes laufendes Projekt.
        public ?int $projectId = null,
    ) {}
}
