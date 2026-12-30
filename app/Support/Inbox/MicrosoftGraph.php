<?php

namespace App\Support\Inbox;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Liest über Microsoft Graph: wer angemeldet ist und welche Nachrichten
 * seit einem Zeitpunkt im Posteingang liegen. Nur lesend.
 */
class MicrosoftGraph
{
    private const BASE = 'https://graph.microsoft.com/v1.0';

    private const PAGE_SIZE = 50;

    /**
     * @return array{address: string, name: string|null}
     */
    public function profile(string $accessToken): array
    {
        $response = $this->get($accessToken, self::BASE.'/me', ['$select' => 'displayName,mail,userPrincipalName']);

        $address = $response->json('mail') ?: $response->json('userPrincipalName');

        if (! is_string($address) || $address === '') {
            throw new MailboxException('Microsoft hat keine E-Mail-Adresse für dieses Konto geliefert.');
        }

        $name = $response->json('displayName');

        return ['address' => mb_strtolower($address), 'name' => is_string($name) ? $name : null];
    }

    /**
     * Nachrichten im Posteingang seit $since, neueste zuerst.
     *
     * @return list<IncomingMail>
     */
    public function inboxMessages(string $accessToken, ?string $sharedAddress, CarbonImmutable $since, int $limit): array
    {
        $owner = $sharedAddress === null ? 'me' : 'users/'.rawurlencode($sharedAddress);
        $url = self::BASE."/{$owner}/mailFolders/inbox/messages";
        $query = [
            '$select' => 'id,internetMessageId,conversationId,subject,bodyPreview,body,from,receivedDateTime,hasAttachments,webLink',
            '$filter' => 'receivedDateTime ge '.$since->utc()->format('Y-m-d\TH:i:s\Z'),
            '$orderby' => 'receivedDateTime desc',
            '$top' => (string) min(self::PAGE_SIZE, $limit),
        ];

        $mails = [];

        while ($url !== null && count($mails) < $limit) {
            $response = $this->get($accessToken, $url, $query, $sharedAddress);

            $page = $response->json();
            $page = is_array($page) ? $page : [];
            $items = $page['value'] ?? null;

            foreach (is_array($items) ? $items : [] as $item) {
                $mail = is_array($item) ? IncomingMail::fromGraph($item) : null;

                if ($mail !== null && count($mails) < $limit) {
                    $mails[] = $mail;
                }
            }

            // Die Folgeseite kommt als fertige Adresse – unverändert übernehmen.
            // Direkt aus dem Feld gelesen: der Punkt im Namen ist kein Pfad.
            $next = $page['@odata.nextLink'] ?? null;
            $url = is_string($next) && str_starts_with($next, self::BASE.'/') ? $next : null;
            $query = [];
        }

        return $mails;
    }

    /**
     * @param  array<string, string>  $query
     */
    private function get(string $accessToken, string $url, array $query, ?string $sharedAddress = null): Response
    {
        try {
            // Ohne eigene Abfrage bleibt die der Adresse erhalten (Folgeseite).
            $response = $query === []
                ? $this->client($accessToken)->get($url)
                : $this->client($accessToken)->get($url, $query);
        } catch (ConnectionException $e) {
            throw new MailboxException('Microsoft ist gerade nicht erreichbar. Bitte später erneut versuchen.', previous: $e);
        }

        if ($response->successful()) {
            return $response;
        }

        Log::warning('Microsoft Graph meldet einen Fehler', [
            'status' => $response->status(),
            'code' => $response->json('error.code'),
            'message' => mb_substr((string) $response->json('error.message'), 0, 300),
        ]);

        throw match ($response->status()) {
            401 => new MailboxException(
                'Microsoft hat den Zugriff abgelehnt. Bitte das Postfach neu verbinden.',
                needsReconnect: true,
            ),
            403, 404 => new MailboxException($sharedAddress === null
                ? 'Auf den Posteingang kann nicht zugegriffen werden. Bitte das Postfach neu verbinden und dem Lesezugriff zustimmen.'
                : "Auf das geteilte Postfach {$sharedAddress} kann nicht zugegriffen werden. Hat das angemeldete Konto dort Vollzugriff?"),
            default => new MailboxException('Microsoft hat die Abfrage nicht beantwortet. Bitte später erneut versuchen.'),
        };
    }

    private function client(string $accessToken): PendingRequest
    {
        return Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(30)
            // Ein zweiter Versuch nur bei Störungen auf Microsofts Seite.
            ->retry(2, 500, fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->serverError()), throw: false)
            ->withHeaders(['Prefer' => 'outlook.body-content-type="text"']);
    }
}
