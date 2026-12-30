<?php

namespace App\Support\Inbox;

use Carbon\CarbonImmutable;

final readonly class TokenSet
{
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken,
        public CarbonImmutable $expiresAt,
    ) {}
}
