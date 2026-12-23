<?php

namespace GlpiPlugin\Gdrivestorage;

use Config;
use GLPIKey;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Acceso a la configuración del plugin, con cifrado de secretos mediante GLPIKey.
 */
final class Settings
{
    public const CONTEXT = 'plugin:gdrivestorage';

    public const AUTH_OAUTH = 'oauth';
    public const AUTH_SERVICE_ACCOUNT = 'service_account';

    public const STEP_REQUIREMENTS = 1;
    public const STEP_AUTH_MODE = 2;
    public const STEP_CREDENTIALS = 3;
    public const STEP_CONNECTION = 4;
    public const STEP_FOLDER = 5;

    public const CACHE_MIN_DAYS = 0;
    public const CACHE_MAX_DAYS = 15;
    public const CACHE_DEFAULT_DAYS = 0;

    public const MAX_FILE_MB_DEFAULT = 0;
    public const MAX_FILE_MB_LIMIT = 2048;
    public const CHUNK_MB_DEFAULT = 8;
    public const CHUNK_MB_MIN = 1;
    public const CHUNK_MB_MAX = 32;

    public const LOG_LEVELS = ['error', 'info', 'debug'];
    public const LOG_LEVEL_DEFAULT = 'info';

    private const MAX_JSON_BYTES = 65536;

    /**
     * Valores crudos almacenados en glpi_configs.
     */
    public static function raw(): array
    {
        return Config::getConfigurationValues(self::CONTEXT);
    }

    /**
     * Valores públicos para la interfaz (nunca incluye secretos).
     */
    public static function all(): array
    {
        $values = self::raw();

        $authMode = self::authMode();
        $oauthCredentials = self::hasOAuthClientCredentials();

        $public = [
            'auth_mode' => $authMode,
            'setup_step' => self::setupStep(),
            'setup_complete' => self::isSetupComplete(),
            'is_provisioned' => self::isProvisioned(),
            'is_configured' => self::isConfigured(),
            'oauth_client_id' => (string) ($values['oauth_client_id'] ?? ''),
            'oauth_project_number' => (string) ($values['oauth_project_number'] ?? ''),
            'has_oauth_client_secret' => self::hasStoredSecret($values, 'oauth_client_secret'),
            'has_picker_api_key' => self::hasStoredSecret($values, 'picker_api_key'),
            'has_oauth_refresh_token' => self::hasStoredSecret($values, 'oauth_refresh_token'),
            'oauth_connected_email' => (string) ($values['oauth_connected_email'] ?? ''),
            'oauth_connected_at' => (string) ($values['oauth_connected_at'] ?? ''),
            'oauth_last_error' => (string) ($values['oauth_last_error'] ?? ''),
            'has_service_account' => self::hasStoredSecret($values, 'service_account_json'),
            'service_account_email' => (string) ($values['client_email'] ?? ''),
            'root_folder_id' => (string) ($values['root_folder_id'] ?? ''),
            'folder_name' => (string) ($values['folder_name'] ?? ''),
            'cache_days' => self::cacheDays(),
            'delete_local' => self::deleteLocal(),
            'max_file_mb' => self::maxFileMb(),
            'chunk_mb' => self::chunkMb(),
            'log_level' => self::logLevel(),
            'last_test_at' => (string) ($values['last_test_at'] ?? ''),
            'last_test_ok' => (string) ($values['last_test_ok'] ?? ''),
            'last_test_error' => (string) ($values['last_test_error'] ?? ''),
            'redirect_uri' => self::redirectUri(),
            'origin' => self::origin(),
            'url_base' => self::urlBase(),
            'has_https' => self::hasHttps(),
        ];

        // Compatibilidad con plantillas/versiones previas.
        $public['has_credentials'] = $authMode === self::AUTH_OAUTH
            ? $oauthCredentials
            : $public['has_service_account'];
        $public['client_email'] = $public['service_account_email'];

        return $public;
    }

    public static function authMode(): string
    {
        $values = self::raw();
        $mode = (string) ($values['auth_mode'] ?? '');

        if (in_array($mode, [self::AUTH_OAUTH, self::AUTH_SERVICE_ACCOUNT], true)) {
            return $mode;
        }

        // Instalaciones previas: solo existía Service Account.
        if (!empty($values['service_account_json'])) {
            return self::AUTH_SERVICE_ACCOUNT;
        }

        return '';
    }

    public static function setupStep(): int
    {
        $step = (int) (self::raw()['setup_step'] ?? self::STEP_REQUIREMENTS);

        return max(self::STEP_REQUIREMENTS, min(self::STEP_FOLDER, $step));
    }

    public static function isSetupComplete(): bool
    {
        $values = self::raw();

        if (array_key_exists('setup_complete', $values)) {
            return (string) $values['setup_complete'] === '1';
        }

        // Instalación previa con Service Account ya operativa.
        return self::authMode() === self::AUTH_SERVICE_ACCOUNT
            && !empty($values['service_account_json'])
            && !empty($values['root_folder_id']);
    }

    /**
     * Credenciales y carpeta presentes, aunque todavía no se haya superado la prueba final.
     */
    public static function isProvisioned(): bool
    {
        $values = self::raw();
        $folder = (string) ($values['root_folder_id'] ?? '');

        if ($folder === '') {
            return false;
        }

        $mode = self::authMode();
        if ($mode === self::AUTH_OAUTH) {
            return self::hasOAuthClientCredentials() && self::hasStoredSecret($values, 'oauth_refresh_token');
        }

        if ($mode === self::AUTH_SERVICE_ACCOUNT) {
            return self::hasStoredSecret($values, 'service_account_json');
        }

        return false;
    }

    /**
     * Plugin listo para interceptar documentos.
     */
    public static function isConfigured(): bool
    {
        return self::isSetupComplete() && self::isProvisioned();
    }

    public static function saveSetupStep(int $step): void
    {
        $step = max(self::STEP_REQUIREMENTS, min(self::STEP_FOLDER, $step));
        Config::setConfigurationValues(self::CONTEXT, ['setup_step' => (string) $step]);
    }

    public static function saveAuthMode(string $mode): void
    {
        if (!in_array($mode, [self::AUTH_OAUTH, self::AUTH_SERVICE_ACCOUNT], true)) {
            throw new InvalidArgumentException('Modo de autenticación no válido.');
        }

        $current = self::authMode();
        $data = ['auth_mode' => $mode];

        if ($current !== $mode) {
            $data['setup_complete'] = '0';
            $data['last_test_at'] = '';
            $data['last_test_ok'] = '';
            $data['last_test_error'] = '';
        }

        Config::setConfigurationValues(self::CONTEXT, $data);
    }

    public static function hasOAuthClientCredentials(): bool
    {
        $values = self::raw();

        return trim((string) ($values['oauth_client_id'] ?? '')) !== ''
            && self::hasStoredSecret($values, 'oauth_client_secret');
    }

    public static function oauthClientId(): string
    {
        return trim((string) (self::raw()['oauth_client_id'] ?? ''));
    }

    public static function oauthClientSecret(): string
    {
        return self::decryptStored('oauth_client_secret');
    }

    public static function pickerApiKey(): string
    {
        return self::decryptStored('picker_api_key');
    }

    public static function oauthProjectNumber(): string
    {
        return trim((string) (self::raw()['oauth_project_number'] ?? ''));
    }

    public static function oauthRefreshToken(): string
    {
        return self::decryptStored('oauth_refresh_token');
    }

    public static function oauthConnectedEmail(): string
    {
        return (string) (self::raw()['oauth_connected_email'] ?? '');
    }

    public static function saveOAuthCredentials(
        string $clientId,
        string $clientSecret,
        string $apiKey,
        string $projectNumber
    ): void {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        $apiKey = trim($apiKey);
        $projectNumber = trim($projectNumber);

        if (!preg_match('/^[0-9A-Za-z._-]+\.apps\.googleusercontent\.com$/', $clientId)) {
            throw new InvalidArgumentException(
                'El Client ID debe tener el formato *.apps.googleusercontent.com.'
            );
        }

        if (!preg_match('/^\d+$/', $projectNumber)) {
            throw new InvalidArgumentException('El número de proyecto debe contener solo dígitos.');
        }

        $values = self::raw();
        $hasSecret = self::hasStoredSecret($values, 'oauth_client_secret');
        $hasApiKey = self::hasStoredSecret($values, 'picker_api_key');

        if ($clientSecret === '' && !$hasSecret) {
            throw new InvalidArgumentException('Debe indicar el Client secret de OAuth.');
        }
        if ($apiKey === '' && !$hasApiKey) {
            throw new InvalidArgumentException('Debe indicar la API key de Google Picker.');
        }
        if ($apiKey !== '' && !preg_match('/^[A-Za-z0-9_-]{20,}$/', $apiKey)) {
            throw new InvalidArgumentException('La API key de Google Picker no tiene un formato válido.');
        }

        $oldClientId = trim((string) ($values['oauth_client_id'] ?? ''));
        $credentialsChanged = $oldClientId !== $clientId;

        if ($clientSecret !== '') {
            $oldSecret = $hasSecret ? self::oauthClientSecret() : '';
            if (!hash_equals($oldSecret, $clientSecret)) {
                $credentialsChanged = true;
            }
        }

        $data = [
            'oauth_client_id' => $clientId,
            'oauth_project_number' => $projectNumber,
        ];

        if ($clientSecret !== '') {
            $data += self::encryptForStorage('oauth_client_secret', $clientSecret);
        }
        if ($apiKey !== '') {
            $data += self::encryptForStorage('picker_api_key', $apiKey);
        }

        // Un cambio de cliente OAuth invalida los tokens emitidos al cliente anterior.
        if ($credentialsChanged && $oldClientId !== '') {
            $data += [
                'oauth_refresh_token' => '',
                'oauth_refresh_token_encrypted' => '0',
                'oauth_connected_email' => '',
                'oauth_connected_at' => '',
                'setup_complete' => '0',
            ];
        }

        Config::setConfigurationValues(self::CONTEXT, $data);
    }

    public static function saveOAuthToken(string $refreshToken, string $email): void
    {
        if (trim($refreshToken) === '') {
            throw new InvalidArgumentException('Google no devolvió un refresh token.');
        }

        $data = self::encryptForStorage('oauth_refresh_token', $refreshToken);
        $data += [
            'oauth_connected_email' => trim($email),
            'oauth_connected_at' => date('Y-m-d H:i:s'),
            'oauth_last_error' => '',
        ];

        Config::setConfigurationValues(self::CONTEXT, $data);
    }

    public static function updateOAuthRefreshToken(string $refreshToken): void
    {
        if (trim($refreshToken) === '') {
            return;
        }

        Config::setConfigurationValues(self::CONTEXT, self::encryptForStorage('oauth_refresh_token', $refreshToken));
    }

    public static function clearOAuthConnection(): void
    {
        Config::setConfigurationValues(self::CONTEXT, [
            'oauth_refresh_token' => '',
            'oauth_refresh_token_encrypted' => '0',
            'oauth_connected_email' => '',
            'oauth_connected_at' => '',
            'oauth_last_error' => '',
            'setup_complete' => '0',
            'last_test_at' => '',
            'last_test_ok' => '',
            'last_test_error' => '',
        ]);
    }

    public static function setOAuthLastError(string $message): void
    {
        Config::setConfigurationValues(self::CONTEXT, ['oauth_last_error' => $message]);
    }

    public static function serviceAccountJson(): ?string
    {
        $json = self::decryptStored('service_account_json');

        return $json === '' ? null : $json;
    }

    public static function serviceAccountEmail(): string
    {
        return (string) (self::raw()['client_email'] ?? '');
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

        $stored = self::encryptForStorage('service_account_json', $json);
        $stored += [
            'client_email' => (string) $data['client_email'],
            'setup_complete' => '0',
            'last_test_at' => '',
            'last_test_ok' => '',
            'last_test_error' => '',
        ];

        Config::setConfigurationValues(self::CONTEXT, $stored);
    }

    public static function uploadedServiceAccountJson(): ?string
    {
        if (
            isset($_FILES['service_account_file'])
            && is_array($_FILES['service_account_file'])
            && ($_FILES['service_account_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
        ) {
            if ((int) $_FILES['service_account_file']['size'] > self::MAX_JSON_BYTES) {
                throw new InvalidArgumentException('El archivo JSON supera el tamaño permitido.');
            }

            $content = file_get_contents($_FILES['service_account_file']['tmp_name']);

            if ($content === false || trim($content) === '') {
                throw new InvalidArgumentException('No se pudo leer el archivo JSON.');
            }

            return $content;
        }

        $pasted = trim((string) ($_POST['service_account_json'] ?? ''));

        return $pasted === '' ? null : $pasted;
    }

    public static function saveFolder(string $folderId, string $folderName = ''): void
    {
        $folderId = trim($folderId);
        $folderName = trim($folderName);

        if (!self::isValidFolderId($folderId)) {
            throw new InvalidArgumentException('El ID de la carpeta no tiene un formato válido.');
        }

        $current = (string) (self::raw()['root_folder_id'] ?? '');
        $data = [
            'root_folder_id' => $folderId,
            'folder_name' => $folderName,
        ];

        if ($current !== $folderId) {
            $data += [
                'setup_complete' => '0',
                'last_test_at' => '',
                'last_test_ok' => '',
                'last_test_error' => '',
            ];
        }

        Config::setConfigurationValues(self::CONTEXT, $data);
    }

    public static function isValidFolderId(string $folderId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{5,255}$/', $folderId);
    }

    public static function markTestResult(bool $success, string $error = ''): void
    {
        $data = [
            'last_test_at' => date('Y-m-d H:i:s'),
            'last_test_ok' => $success ? '1' : '0',
            'last_test_error' => $success ? '' : $error,
        ];

        if ($success) {
            $data['setup_complete'] = '1';
            $data['setup_step'] = (string) self::STEP_FOLDER;
            $data['oauth_last_error'] = '';
        }

        Config::setConfigurationValues(self::CONTEXT, $data);
    }

    public static function deleteLocal(): bool
    {
        $values = self::raw();

        if (!array_key_exists('delete_local', $values)) {
            return true;
        }

        return (string) $values['delete_local'] === '1';
    }

    public static function maxFileMb(): int
    {
        $value = (int) (self::raw()['max_file_mb'] ?? self::MAX_FILE_MB_DEFAULT);

        return max(0, min(self::MAX_FILE_MB_LIMIT, $value));
    }

    /**
     * Límite efectivo en bytes. 0 significa sin límite adicional.
     */
    public static function maxUploadBytes(): int
    {
        global $CFG_GLPI;

        $mb = self::maxFileMb();
        if ($mb <= 0) {
            $mb = (int) ($CFG_GLPI['document_max_size'] ?? 0);
        }
        if ($mb <= 0) {
            return 0;
        }

        return $mb * 1024 * 1024;
    }

    public static function chunkMb(): int
    {
        $value = (int) (self::raw()['chunk_mb'] ?? self::CHUNK_MB_DEFAULT);

        return max(self::CHUNK_MB_MIN, min(self::CHUNK_MB_MAX, $value));
    }

    public static function chunkBytes(): int
    {
        return self::chunkMb() * 1024 * 1024;
    }

    public static function cacheDays(): int
    {
        $values = self::raw();
        if (!array_key_exists('cache_days', $values)) {
            return self::CACHE_DEFAULT_DAYS;
        }

        $value = (int) $values['cache_days'];

        return max(self::CACHE_MIN_DAYS, min(self::CACHE_MAX_DAYS, $value));
    }

    public static function logLevel(): string
    {
        $level = (string) (self::raw()['log_level'] ?? self::LOG_LEVEL_DEFAULT);

        return in_array($level, self::LOG_LEVELS, true) ? $level : self::LOG_LEVEL_DEFAULT;
    }

    public static function saveOptions(
        bool $deleteLocal,
        int $maxFileMb,
        int $chunkMb,
        int $cacheDays,
        string $logLevel
    ): void {
        if ($maxFileMb < 0 || $maxFileMb > self::MAX_FILE_MB_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'El límite de archivo debe estar entre 0 y %d MB (0 = usar límite de GLPI).',
                self::MAX_FILE_MB_LIMIT
            ));
        }

        if ($chunkMb < self::CHUNK_MB_MIN || $chunkMb > self::CHUNK_MB_MAX) {
            throw new InvalidArgumentException(sprintf(
                'El tamaño de bloque debe estar entre %d y %d MB.',
                self::CHUNK_MB_MIN,
                self::CHUNK_MB_MAX
            ));
        }

        if ($cacheDays < self::CACHE_MIN_DAYS || $cacheDays > self::CACHE_MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                'Los días de caché deben estar entre %d y %d.',
                self::CACHE_MIN_DAYS,
                self::CACHE_MAX_DAYS
            ));
        }

        if (!in_array($logLevel, self::LOG_LEVELS, true)) {
            throw new InvalidArgumentException('Nivel de log no válido.');
        }

        Config::setConfigurationValues(self::CONTEXT, [
            'delete_local' => $deleteLocal ? '1' : '0',
            'max_file_mb' => (string) $maxFileMb,
            'chunk_mb' => (string) $chunkMb,
            'cache_days' => (string) $cacheDays,
            'log_level' => $logLevel,
        ]);
    }

    public static function deleteAll(bool $includeSetupState = true): void
    {
        $values = self::raw();
        if ($values === []) {
            return;
        }

        $keys = array_keys($values);
        if (!$includeSetupState) {
            $keys = array_values(array_filter($keys, static function (string $key): bool {
                return !in_array($key, [
                    'setup_step',
                    'setup_complete',
                    'last_test_at',
                    'last_test_ok',
                    'last_test_error',
                ], true);
            }));
        }

        Config::deleteConfigurationValues(self::CONTEXT, $keys);
    }

    public static function urlBase(): string
    {
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
    }

    public static function hasHttps(): bool
    {
        return str_starts_with(strtolower(self::urlBase()), 'https://');
    }

    public static function origin(): string
    {
        $parts = parse_url(self::urlBase());
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    public static function redirectUri(): string
    {
        $base = self::urlBase();

        return $base === ''
            ? ''
            : $base . '/plugins/gdrivestorage/front/oauth.callback.php';
    }

    private static function hasStoredSecret(array $values, string $key): bool
    {
        return trim((string) ($values[$key] ?? '')) !== '';
    }

    private static function decryptStored(string $key): string
    {
        $values = self::raw();
        $stored = (string) ($values[$key] ?? '');

        if ($stored === '') {
            return '';
        }

        if ((string) ($values[self::encryptedFlagKey($key)] ?? '0') !== '1') {
            return $stored;
        }

        if (!class_exists(GLPIKey::class)) {
            throw new RuntimeException('La clase GLPIKey no está disponible para descifrar la configuración.');
        }

        try {
            $plain = (new GLPIKey())->decrypt($stored);
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo descifrar la configuración almacenada: ' . $e->getMessage(), 0, $e);
        }

        if ($plain === null || $plain === '') {
            throw new RuntimeException('No se pudo descifrar la configuración almacenada.');
        }

        return $plain;
    }

    /**
     * Devuelve los pares clave/valor listos para guardar un secreto cifrado.
     *
     * En GLPI 12, si el campo está declarado en el hook secured_configs, la propia
     * capa Config cifra el valor con GLPIKey al guardarlo (y lo migra al rotar la
     * clave). En ese caso se guarda en claro y se deja que Config lo cifre.
     * Si el hook no está disponible se cifra aquí manualmente.
     */
    private static function encryptForStorage(string $key, string $plain): array
    {
        $encrypted = false;

        if (class_exists(GLPIKey::class)) {
            try {
                $glpikey = new GLPIKey();
                if (method_exists($glpikey, 'isConfigSecured') && $glpikey->isConfigSecured(self::CONTEXT, $key)) {
                    return [
                        $key => $plain,
                        self::encryptedFlagKey($key) => '1',
                    ];
                }
                $plain = $glpikey->encrypt($plain);
                $encrypted = true;
            } catch (Throwable $e) {
                throw new RuntimeException('No se pudo cifrar el secreto con GLPIKey: ' . $e->getMessage(), 0, $e);
            }
        }

        return [
            $key => $plain,
            self::encryptedFlagKey($key) => $encrypted ? '1' : '0',
        ];
    }

    private static function encryptedFlagKey(string $key): string
    {
        return $key === 'service_account_json' ? 'service_account_encrypted' : $key . '_encrypted';
    }
}
