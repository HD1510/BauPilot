<?php

namespace App\Support\Inbox;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Anmeldung am Microsoft-365-Postfach (OAuth 2.0, Authorization Code
 * mit PKCE). Die App liest nur: Mail.Read – sie verschickt, verschiebt
 * und löscht nichts. Client-ID und -Schlüssel der App-Registrierung
 * stehen ausschließlich in der .env.
 */
class MicrosoftOAuth
{
    private const SCOPES = ['offline_access', 'User.Read', 'Mail.Read'];

    // Zusätzlich nötig, wenn ein geteiltes Postfach mitgelesen wird.
    private const SHARED_SCOPE = 'Mail.Read.Shared';

    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function redirectUri(): string
    {
        return route('mailbox.callback');
    }

    public function authorizeUrl(string $state, string $codeVerifier, bool $shared): string
    {
        $scopes = $shared ? [...self::SCOPES, self::SHARED_SCOPE] : self::SCOPES;

        return $this->endpoint('authorize').'?'.http_build_query([
            'client_id' => $this->clientId(),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'response_mode' => 'query',
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'code_challenge' => self::challenge($codeVerifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code, string $codeVerifier): TokenSet
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $codeVerifier,
        ]);
    }

    public function refresh(string $refreshToken): TokenSet
    {
        return $this->token([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    public static function challenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function token(array $parameters): TokenSet
    {
        if (! $this->configured()) {
            throw new MailboxException('Die Microsoft-Anbindung ist am Server noch nicht eingerichtet.');
        }

        try {
            $response = Http::asForm()->timeout(20)->post($this->endpoint('token'), [
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
                ...$parameters,
            ]);
        } catch (ConnectionException $e) {
            throw new MailboxException('Microsoft ist gerade nicht erreichbar. Bitte später erneut versuchen.', previous: $e);
        }

        $accessToken = $response->json('access_token');

        if ($response->failed() || ! is_string($accessToken) || $accessToken === '') {
            $error = (string) $response->json('error');

            // Nur Fehlercode und Beschreibung – nie Tokens oder Schlüssel.
            Log::warning('Microsoft-Anmeldung fehlgeschlagen', [
                'status' => $response->status(),
                'error' => $error,
                'description' => mb_substr((string) $response->json('error_description'), 0, 300),
            ]);

            throw match ($error) {
                'invalid_grant', 'interaction_required' => new MailboxException(
                    'Die Verbindung zum Postfach ist abgelaufen oder wurde widerrufen. Bitte das Postfach neu verbinden.',
                    needsReconnect: true,
                ),
                'invalid_client', 'unauthorized_client' => new MailboxException(
                    'Microsoft hat die Anmeldung der App abgelehnt – der Client-Schlüssel ist falsch oder abgelaufen (MICROSOFT_CLIENT_SECRET).',
                ),
                default => new MailboxException('Die Anmeldung bei Microsoft ist fehlgeschlagen. Bitte erneut versuchen.'),
            };
        }

        $refreshToken = $response->json('refresh_token');

        return new TokenSet(
            $accessToken,
            is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            CarbonImmutable::now()->addSeconds(max(60, (int) $response->json('expires_in', 3600))),
        );
    }

    private function endpoint(string $kind): string
    {
        $tenant = (string) config('services.microsoft.tenant') ?: 'organizations';

        return 'https://login.microsoftonline.com/'.rawurlencode($tenant).'/oauth2/v2.0/'.$kind;
    }

    private function clientId(): string
    {
        return (string) config('services.microsoft.client_id');
    }

    private function clientSecret(): string
    {
        return (string) config('services.microsoft.client_secret');
    }
}
