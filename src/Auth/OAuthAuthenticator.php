<?php

namespace GlpiPlugin\Gdrivestorage\Auth;

use Google\Client;
use Google\Service\Drive;
use GlpiPlugin\Gdrivestorage\Settings;
use RuntimeException;
use Throwable;

final class OAuthAuthenticator implements AuthenticatorInterface
{
    public const SCOPE_EMAIL = 'https://www.googleapis.com/auth/userinfo.email';

    private string $clientId;
    private string $clientSecret;
    private string $refreshToken;
    private string $redirectUri;

    public function __construct(
        string $clientId,
        string $clientSecret,
        string $refreshToken,
        string $redirectUri
    ) {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->refreshToken = $refreshToken;
        $this->redirectUri = $redirectUri;
    }

    public function getName(): string
    {
        return Settings::AUTH_OAUTH;
    }

    /**
     * @return string[]
     */
    public static function scopes(): array
    {
        return [
            Drive::DRIVE_FILE,
            self::SCOPE_EMAIL,
        ];
    }

    public function configureClient(Client $client): void
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new RuntimeException('Faltan las credenciales OAuth (Client ID o Client secret).');
        }

        $client->setApplicationName('GLPI GDrive Storage');
        $client->setClientId($this->clientId);
        $client->setClientSecret($this->clientSecret);
        if ($this->redirectUri !== '') {
            $client->setRedirectUri($this->redirectUri);
        }
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(true);
        $client->setScopes(self::scopes());

        if ($this->refreshToken === '') {
            throw new RuntimeException('La cuenta de Google no está conectada. Complete el paso de conexión.');
        }

        $client->setRefreshToken($this->refreshToken);

        try {
            $token = $client->fetchAccessTokenWithRefreshToken($this->refreshToken);
        } catch (Throwable $e) {
            $message = self::friendlyError($e);
            Settings::setOAuthLastError($message);
            throw new RuntimeException($message, 0, $e);
        }

        if (!is_array($token) || empty($token['access_token'])) {
            $error = is_array($token)
                ? (string) ($token['error_description'] ?? $token['error'] ?? 'Respuesta inválida de Google.')
                : 'Respuesta inválida de Google.';
            $message = 'No se pudo renovar el acceso a Google Drive: ' . $error;
            Settings::setOAuthLastError($message);
            throw new RuntimeException($message);
        }

        if (!empty($token['refresh_token']) && $token['refresh_token'] !== $this->refreshToken) {
            Settings::updateOAuthRefreshToken((string) $token['refresh_token']);
        }
    }

    public static function friendlyError(Throwable $e): string
    {
        $raw = $e->getMessage();

        if (stripos($raw, 'invalid_grant') !== false) {
            return 'La autorización de Google fue revocada o expiró. Vuelva a conectar la cuenta de Google.';
        }
        if (stripos($raw, 'invalid_client') !== false) {
            return 'El Client ID o Client secret de OAuth no son válidos.';
        }

        return 'Error de autenticación con Google: ' . $raw;
    }
}
