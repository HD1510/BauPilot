<?php

namespace App\Support\Inbox;

/**
 * Erkanntes Projekt zu einer E-Mail.
 */
final readonly class ProjectMatch
{
    // Sichere Hinweise – die KI überschreibt sie nicht.
    public const SOURCE_THREAD = 'thread';

    public const SOURCE_TEXT = 'text';

    public const SOURCE_MANUAL = 'manual';

    // Vermutungen – mit KI entscheidet deren Einschätzung.
    public const SOURCE_CUSTOMER = 'customer';

    public const SOURCE_AI = 'ai';

    public const FIRM = [self::SOURCE_THREAD, self::SOURCE_TEXT, self::SOURCE_MANUAL];

    public function __construct(
        public int $id,
        public string $source,
    ) {}
}
