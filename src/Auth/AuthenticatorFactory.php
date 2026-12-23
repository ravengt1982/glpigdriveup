<?php

namespace GlpiPlugin\Gdrivestorage\Auth;

use GlpiPlugin\Gdrivestorage\Settings;
use RuntimeException;

final class AuthenticatorFactory
{
    public static function fromSettings(): AuthenticatorInterface
    {
        $mode = Settings::authMode();

        if ($mode === Settings::AUTH_OAUTH) {
            $clientId = Settings::oauthClientId();
            $clientSecret = Settings::oauthClientSecret();
            $refreshToken = Settings::oauthRefreshToken();

            if ($clientId === '' || $clientSecret === '') {
                throw new RuntimeException('Faltan las credenciales OAuth del plugin.');
            }
            if ($refreshToken === '') {
                throw new RuntimeException('La cuenta de Google no está conectada.');
            }

            return new OAuthAuthenticator(
                $clientId,
                $clientSecret,
                $refreshToken,
                Settings::redirectUri()
            );
        }

        if ($mode === Settings::AUTH_SERVICE_ACCOUNT) {
            $json = Settings::serviceAccountJson();
            if ($json === null) {
                throw new RuntimeException('Falta el archivo JSON de la cuenta de servicio.');
            }

            $credentials = json_decode($json, true);
            if (!is_array($credentials)) {
                throw new RuntimeException('El JSON de la cuenta de servicio está dañado.');
            }

            return new ServiceAccountAuthenticator($credentials);
        }

        throw new RuntimeException('El modo de autenticación no está configurado.');
    }
}
