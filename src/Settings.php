<?php

namespace GlpiPlugin\Gdrivestorage;

use Config;
use GLPIKey;
use InvalidArgumentException;

final class Settings
{
    public const CONTEXT = 'plugin:gdrivestorage';
    public const CACHE_MIN_DAYS = 7;
    public const CACHE_MAX_DAYS = 15;
    public const CACHE_DEFAULT_DAYS = 7;
    private const MAX_JSON_BYTES = 65536;

    public static function all(): array
    {
        $values = Config::getConfigurationValues(self::CONTEXT);

        return [
            'root_folder_id' => (string) ($values['root_folder_id'] ?? ''),
            'cache_days' => (int) ($values['cache_days'] ?? self::CACHE_DEFAULT_DAYS),
            'client_email' => (string) ($values['client_email'] ?? ''),
            'has_credentials' => !empty($values['service_account_json']),
        ];
    }

    public static function isConfigured(): bool
    {
        $settings = self::all();

        return $settings['has_credentials'] && $settings['root_folder_id'] !== '';
    }

    public static function serviceAccountJson(): ?string
    {
        $values = Config::getConfigurationValues(self::CONTEXT);
        $stored = (string) ($values['service_account_json'] ?? '');

        if ($stored === '') {
            return null;
        }

        if (($values['service_account_encrypted'] ?? '0') === '1') {
            return (new GLPIKey())->decrypt($stored);
        }

        return $stored;
    }

    public static function saveSettings(string $rootFolderId, int $cacheDays): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{10,}$/', $rootFolderId)) {
            throw new InvalidArgumentException('El ID de la Unidad compartida no tiene un formato válido.');
        }

        if ($cacheDays < self::CACHE_MIN_DAYS || $cacheDays > self::CACHE_MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                'Los días de caché deben estar entre %d y %d.',
                self::CACHE_MIN_DAYS,
                self::CACHE_MAX_DAYS
            ));
        }

        Config::setConfigurationValues(self::CONTEXT, [
            'root_folder_id' => $rootFolderId,
            'cache_days' => (string) $cacheDays,
        ]);
    }

    public static function saveServiceAccount(string $json): void
    {
        $data = json_decode($json, true);

        if (
            !is_array($data)
            || ($data['type'] ?? '') !== 'service_account'
            || empty($data['private_key'])
            || empty($data['client_email'])
        ) {
            throw new InvalidArgumentException('El archivo no es una clave JSON válida de cuenta de servicio.');
        }

        $encrypted = class_exists(GLPIKey::class);
        $value = $encrypted ? (new GLPIKey())->encrypt($json) : $json;

        Config::setConfigurationValues(self::CONTEXT, [
            'service_account_json' => $value,
            'service_account_encrypted' => $encrypted ? '1' : '0',
            'client_email' => (string) $data['client_email'],
        ]);
    }

    public static function uploadedServiceAccountJson(): ?string
    {
        if (
            isset($_FILES['service_account_file']['error'])
            && $_FILES['service_account_file']['error'] === UPLOAD_ERR_OK
        ) {
            if ($_FILES['service_account_file']['size'] > self::MAX_JSON_BYTES) {
                throw new InvalidArgumentException('El archivo JSON supera el tamaño permitido.');
            }

            $content = file_get_contents($_FILES['service_account_file']['tmp_name']);

            return $content === false ? null : $content;
        }

        $pasted = trim((string) ($_POST['service_account_json'] ?? ''));

        return $pasted === '' ? null : $pasted;
    }
}
