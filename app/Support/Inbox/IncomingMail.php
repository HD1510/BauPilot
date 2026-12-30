<?php

namespace App\Support\Inbox;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Eine aus dem Postfach gelesene Nachricht, auf das reduziert, was für
 * Liste und Sortierung nötig ist.
 */
final readonly class IncomingMail
{
    // Für die Sortierung genügt der Anfang der Nachricht.
    public const BODY_LIMIT = 3000;

    public function __construct(
        public string $key,
        public ?string $fromName,
        public ?string $fromEmail,
        public string $subject,
        public string $preview,
        public string $body,
        public bool $hasAttachments,
        public ?string $webLink,
        public CarbonImmutable $receivedAt,
        // Gesprächsverlauf laut Postfach (Antworten teilen ihn sich).
        public ?string $conversationKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $item  Nachricht laut Microsoft Graph
     */
    public static function fromGraph(array $item): ?self
    {
        $id = self::text($item['internetMessageId'] ?? null) ?: self::text($item['id'] ?? null);
        $received = self::text($item['receivedDateTime'] ?? null);

        if ($id === '' || $received === '') {
            return null;
        }

        try {
            $receivedAt = CarbonImmutable::parse($received)->utc();
        } catch (Throwable) {
            return null;
        }

        $sender = is_array($item['from'] ?? null) && is_array($item['from']['emailAddress'] ?? null)
            ? $item['from']['emailAddress']
            : [];
        $body = is_array($item['body'] ?? null) ? $item['body'] : [];
        $preview = self::plain(self::text($item['bodyPreview'] ?? null), 'text');
        $content = self::plain(self::text($body['content'] ?? null), self::text($body['contentType'] ?? null));

        return new self(
            key: sha1($id),
            fromName: self::text($sender['name'] ?? null) ?: null,
            fromEmail: mb_strtolower(self::text($sender['address'] ?? null)) ?: null,
            subject: self::plain(self::text($item['subject'] ?? null), 'text'),
            preview: $preview,
            body: mb_substr($content !== '' ? $content : $preview, 0, self::BODY_LIMIT),
            hasAttachments: (bool) ($item['hasAttachments'] ?? false),
            webLink: self::text($item['webLink'] ?? null) ?: null,
            receivedAt: $receivedAt,
            conversationKey: self::text($item['conversationId'] ?? null) === '' ? null : sha1(self::text($item['conversationId'] ?? null)),
        );
    }

    /**
     * Reiner Text aus einem Nachrichtentext – HTML wird entfernt, auch
     * wenn Microsoft trotz Text-Wunsch HTML liefert.
     */
    public static function plain(string $content, string $contentType): string
    {
        if (strtolower($contentType) === 'html' || preg_match('/<(html|body|div|p|br|table)\b/i', $content) === 1) {
            $content = (string) preg_replace('/<(style|script|head)\b[^>]*>.*?<\/\1>/is', ' ', $content);
            $content = (string) preg_replace('/<(br|\/p|\/div|\/tr|\/li|\/h[1-6])\b[^>]*>/i', "\n", $content);
            $content = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $content = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $content);
        $content = (string) preg_replace('/[ \t]+/u', ' ', $content);
        $content = (string) preg_replace('/ ?\n ?/u', "\n", $content);
        $content = (string) preg_replace('/\n{3,}/u', "\n\n", $content);

        return trim($content);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
