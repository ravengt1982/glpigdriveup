<?php

namespace GlpiPlugin\Gdrivestorage;

use GlpiPlugin\Gdrivestorage\Auth\OAuthAuthenticator;
use Google\Client;
use Google\Service\Oauth2;
use RuntimeException;
use Session;
use Throwable;

final class OAuthManager
{
    private const STATE_KEY = 'gdrivestorage_oauth_state';
    private const STATE_TTL = 900;

    public static function createAuthClient(): Client
    {
        $clientId = Settings::oauthClientId();
        $clientSecret = Settings::oauthClientSecret();
        $redirectUri = Settings::redirectUri();

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Configure primero el Client ID y Client secret de OAuth.');
        }
        if ($redirectUri === '' || !Settings::hasHttps()) {
            throw new RuntimeException('La URL base de GLPI debe usar HTTPS para el flujo OAuth.');
        }

        $client = new Client();
        $client->setApplicationName('GLPI GDrive Storage');
        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setRedirectUri($redirectUri);
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(true);
        $client->setScopes(OAuthAuthenticator::scopes());

        return $client;
    }

    public static function authorizationUrl(string $state): string
    {
        $client = self::createAuthClient();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    public static function createState(): string
    {
        $state = bin2hex(random_bytes(32));
        $_SESSION[self::STATE_KEY] = [
            'state' => $state,
            'expires' => time() + self::STATE_TTL,
            'user' => (int) Session::getLoginUserID(),
        ];

        return $state;
    }

    public static function validateState(string $state): bool
    {
        $saved = $_SESSION[self::STATE_KEY] ?? null;
        unset($_SESSION[self::STATE_KEY]);

        if (!is_array($saved) || empty($saved['state']) || empty($saved['expires'])) {
            return false;
        }
        if ((int) $saved['expires'] < time()) {
            return false;
        }
        if ((int) ($saved['user'] ?? 0) !== (int) Session::getLoginUserID()) {
            return false;
        }

        return hash_equals((string) $saved['state'], $state);
    }

    /**
     * @return array{refresh_token: string, email: string}
     */
    public static function exchangeCode(string $code): array
    {
        $client = self::createAuthClient();

        try {
            $token = $client->fetchAccessTokenWithAuthCode($code);
        } catch (Throwable $e) {
            throw new RuntimeException(OAuthAuthenticator::friendlyError($e), 0, $e);
        }

        if (!is_array($token) || empty($token['access_token'])) {
            $error = is_array($token)
                ? (string) ($token['error_description'] ?? $token['error'] ?? 'Respuesta inválida de Google.')
                : 'Respuesta inválida de Google.';
            throw new RuntimeException('No se pudo obtener el token de Google: ' . $error);
        }

        $client->setAccessToken($token);

        $refreshToken = (string) ($token['refresh_token'] ?? '');
        if ($refreshToken === '') {
            $refreshToken = Settings::oauthRefreshToken();
        }
        if ($refreshToken === '') {
            throw new RuntimeException(
                'Google no devolvió un refresh token. Revise la cuenta en Permisos de terceros y vuelva a conectar.'
            );
        }

        $email = '';
        try {
            $oauth2 = new Oauth2($client);
            $email = (string) $oauth2->userinfo->get()->getEmail();
        } catch (Throwable $e) {
            DocumentHandler::log('OAuth: no se pudo obtener el correo de la cuenta: ' . $e->getMessage(), 'error');
        }

        return [
            'refresh_token' => $refreshToken,
            'email' => $email,
        ];
    }

    public static function revoke(string $token): bool
    {
        if (trim($token) === '') {
            return true;
        }

        try {
            $client = new Client();
            $client->revokeToken($token);

            return true;
        } catch (Throwable $e) {
            DocumentHandler::log('OAuth: no se pudo revocar el token en Google: ' . $e->getMessage(), 'error');

            return false;
        }
    }

    /**
     * Token de corta duración para el Google Picker (solo administradores autenticados).
     *
     * @return array{access_token: string, expires_in: int, api_key: string, app_id: string, origin: string}
     */
    public static function pickerToken(): array
    {
        $apiKey = Settings::pickerApiKey();
        $appId = Settings::oauthProjectNumber();

        if ($apiKey === '') {
            throw new RuntimeException('Falta configurar la API key de Google Picker.');
        }
        if ($appId === '') {
            throw new RuntimeException('Falta configurar el número de proyecto de Google Cloud.');
        }

        $client = new Client();
        $auth = new OAuthAuthenticator(
            Settings::oauthClientId(),
            Settings::oauthClientSecret(),
            Settings::oauthRefreshToken(),
            Settings::redirectUri()
        );
        $auth->configureClient($client);

        $token = $client->getAccessToken();
        if (!is_array($token) || empty($token['access_token'])) {
            throw new RuntimeException('No se pudo obtener un token de acceso para Google Picker.');
        }

        return [
            'access_token' => (string) $token['access_token'],
            'expires_in' => (int) ($token['expires_in'] ?? 3600),
            'api_key' => $apiKey,
            'app_id' => $appId,
            'origin' => Settings::origin(),
        ];
    }

    public static function testConnection(): bool
    {
        try {
            $client = new Client();
            $auth = new OAuthAuthenticator(
                Settings::oauthClientId(),
                Settings::oauthClientSecret(),
                Settings::oauthRefreshToken(),
                Settings::redirectUri()
            );
            $auth->configureClient($client);

            $oauth2 = new Oauth2($client);
            $email = (string) $oauth2->userinfo->get()->getEmail();

            if ($email !== '' && $email !== Settings::oauthConnectedEmail()) {
                \Config::setConfigurationValues(Settings::CONTEXT, ['oauth_connected_email' => $email]);
            }

            return true;
        } catch (Throwable $e) {
            DocumentHandler::log('OAuth testConnection: ' . $e->getMessage(), 'error');

            return false;
        }
    }
}
