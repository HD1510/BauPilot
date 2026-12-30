<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Eine Nachricht, wie Microsoft Graph sie liefert.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function graphMail(array $overrides = []): array
{
    return array_merge([
        'id' => 'AAMk'.Str::random(12),
        'internetMessageId' => '<'.Str::uuid().'@example.at>',
        'subject' => 'Anfrage Badsanierung',
        'bodyPreview' => 'Guten Tag, wir möchten unser Bad sanieren und bitten um ein Angebot.',
        'body' => [
            'contentType' => 'text',
            'content' => 'Guten Tag, wir möchten unser Bad sanieren und bitten um ein Angebot. Mit freundlichen Grüßen, Maria Huber',
        ],
        'from' => ['emailAddress' => ['name' => 'Maria Huber', 'address' => 'Maria.Huber@example.com']],
        'receivedDateTime' => now()->subHour()->toIso8601ZuluString(),
        'hasAttachments' => false,
        'webLink' => 'https://outlook.office365.com/owa/?ItemID=abc',
    ], $overrides);
}

/**
 * Stellt Microsoft nach: Anmeldung, Konto und Posteingang.
 *
 * @param  list<array<string, mixed>>  $mails
 * @param  array<string, mixed>|null  $token  null = Standard-Tokens
 */
function fakeMicrosoft(array $mails = [], ?array $token = null, int $tokenStatus = 200): void
{
    Http::preventStrayRequests();

    Http::fake(function (Request $request) use ($mails, $token, $tokenStatus) {
        $url = $request->url();

        if (str_contains($url, 'login.microsoftonline.com')) {
            return Http::response($token ?? [
                'access_token' => 'access-neu',
                'refresh_token' => 'refresh-neu',
                'expires_in' => 3600,
            ], $tokenStatus);
        }

        if (str_contains($url, '/mailFolders/inbox/messages')) {
            return Http::response(['value' => $mails]);
        }

        if (str_contains($url, 'graph.microsoft.com/v1.0/me')) {
            return Http::response([
                'displayName' => 'Büro',
                'mail' => 'Office@Firma.at',
                'userPrincipalName' => 'office@firma.at',
            ]);
        }

        return Http::response(['error' => ['code' => 'unerwartet']], 500);
    });
}
