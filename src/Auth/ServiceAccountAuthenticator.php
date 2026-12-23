<?php

namespace GlpiPlugin\Gdrivestorage\Auth;

use Google\Client;
use Google\Service\Drive;
use GlpiPlugin\Gdrivestorage\Settings;
use RuntimeException;

final class ServiceAccountAuthenticator implements AuthenticatorInterface
{
    private array $credentials;

    public function __construct(array $credentials)
    {
        if (
            ($credentials['type'] ?? '') !== 'service_account'
            || empty($credentials['private_key'])
            || empty($credentials['client_email'])
        ) {
            throw new RuntimeException('Las credenciales de la cuenta de servicio no son válidas.');
        }

        $this->credentials = $credentials;
    }

    public function getName(): string
    {
        return Settings::AUTH_SERVICE_ACCOUNT;
    }

    public function getClientEmail(): string
    {
        return (string) $this->credentials['client_email'];
    }

    public function configureClient(Client $client): void
    {
        $client->setApplicationName('GLPI GDrive Storage');
        $client->setAuthConfig($this->credentials);
        $client->setScopes([Drive::DRIVE]);
        $client->setDefer(false);
    }
}
