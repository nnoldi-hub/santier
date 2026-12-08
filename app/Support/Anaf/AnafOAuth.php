<?php

namespace App\Support\Anaf;

use App\Models\AnafConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * OAuth 2.0 with logincert.anaf.ro: the user signs in with the qualified
 * certificate once; the application then uses the access token (about 90
 * days) and renews it with the refresh token.
 */
class AnafOAuth
{
    /** Renew the access token when it expires within this many hours. */
    private const REFRESH_MARGIN_HOURS = 48;

    public static function isConfigured(): bool
    {
        return filled(config('services.anaf.client_id')) && filled(config('services.anaf.client_secret'));
    }

    public static function redirectUri(): string
    {
        return config('services.anaf.redirect') ?: url('/anaf/callback');
    }

    public static function authorizationUrl(string $state): string
    {
        return rtrim((string) config('services.anaf.oauth_url'), '/') . '/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.anaf.client_id'),
            'redirect_uri' => self::redirectUri(),
            'token_content_type' => 'jwt',
            'state' => $state,
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?Carbon}
     */
    public static function exchangeCode(string $code): array
    {
        return self::tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
        ]);
    }

    /**
     * A valid access token for the connection, renewed first when it is
     * about to expire.
     */
    public static function accessToken(AnafConnection $connection): string
    {
        $expiresSoon = $connection->expires_at !== null
            && $connection->expires_at->lte(now()->addHours(self::REFRESH_MARGIN_HOURS));

        if (! $expiresSoon) {
            return $connection->access_token;
        }

        if (blank($connection->refresh_token)) {
            throw AnafApiException::reconnect('Autorizarea ANAF a expirat. Conecteaza din nou contul ANAF.');
        }

        try {
            $tokens = self::tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection->refresh_token,
            ]);
        } catch (AnafApiException $exception) {
            // A refused refresh token means the user must sign in again.
            throw AnafApiException::reconnect('Autorizarea ANAF nu a putut fi reinnoita. Conecteaza din nou contul ANAF. (' . $exception->getMessage() . ')');
        }

        $connection->forceFill([
            'access_token' => $tokens['access_token'],
            // ANAF can return a new refresh token; keep the old one otherwise.
            'refresh_token' => $tokens['refresh_token'] ?? $connection->refresh_token,
            'expires_at' => $tokens['expires_at'],
        ])->save();

        return $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $params
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?Carbon}
     */
    private static function tokenRequest(array $params): array
    {
        if (! self::isConfigured()) {
            throw new AnafApiException('Integrarea ANAF nu este configurata pe server (ANAF_CLIENT_ID / ANAF_CLIENT_SECRET).');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(30)
                ->post(rtrim((string) config('services.anaf.oauth_url'), '/') . '/token', $params + [
                    'client_id' => config('services.anaf.client_id'),
                    'client_secret' => config('services.anaf.client_secret'),
                    'token_content_type' => 'jwt',
                ]);
        } catch (ConnectionException) {
            throw new AnafApiException('Serverul ANAF nu raspunde. Incearca din nou mai tarziu.');
        }

        $data = $response->json() ?? [];

        if (! $response->successful() || empty($data['access_token'])) {
            $reason = $data['error_description'] ?? $data['error'] ?? ('HTTP ' . $response->status());

            throw new AnafApiException('ANAF a refuzat autorizarea: ' . $reason);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            'expires_at' => isset($data['expires_in']) ? now()->addSeconds((int) $data['expires_in']) : null,
        ];
    }
}
