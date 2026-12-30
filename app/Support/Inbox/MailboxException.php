<?php

namespace App\Support\Inbox;

use RuntimeException;
use Throwable;

/**
 * Fehler beim Zugriff auf das Postfach – die Meldung ist für die
 * Oberfläche gedacht (deutsch, ohne technische Details).
 */
class MailboxException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $needsReconnect = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
