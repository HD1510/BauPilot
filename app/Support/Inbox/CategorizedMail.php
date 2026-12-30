<?php

namespace App\Support\Inbox;

use App\Enums\MailCategory;

final readonly class CategorizedMail
{
    public function __construct(
        public MailCategory $category,
        public ?string $summary,
        public bool $needsAction,
    ) {}
}
