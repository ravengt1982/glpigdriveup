<?php

use Glpi\Exception\Http\BadRequestHttpException;
use GlpiPlugin\Gdrivestorage\Cron;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\Mapping;
use GlpiPlugin\Gdrivestorage\OAuthManager;
use GlpiPlugin\Gdrivestorage\RemoteDeletions;
use GlpiPlugin\Gdrivestorage\Settings;

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

function plugin_gdrivestorage_install()
{
    global $DB;

    $table = Mapping::TABLE;

    if (!$DB->tableExists($table)) {
        $DB->doQuery(
            "CREATE TABLE `$table` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `documents_id` INT UNSIGNED NOT NULL,
                `drive_file_id` VARCHAR(255) NOT NULL,
                `drive_folder_id` VARCHAR(255) DEFAULT NULL,
                `mime_type` VARCHAR(255) DEFAULT NULL,
                `file_size` BIGINT UNSIGNED DEFAULT NULL,
                `md5_checksum` VARCHAR(32) DEFAULT NULL,
                `cache_expires_at` DATETIME DEFAULT NULL,
                `date_creation` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                `date_mod` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `documents_id` (`documents_id`),
                KEY `drive_file_id` (`drive_file_id`),
                KEY `cache_expires_at` (`cache_expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    $deletions = RemoteDeletions::TABLE;

    if (!$DB->tableExists($deletions)) {
        $DB->doQuery(
            "CREATE TABLE `$deletions` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `documents_id` INT UNSIGNED NOT NULL,
                `drive_file_id` VARCHAR(255) NOT NULL,
                `last_attempt_at` TIMESTAMP NULL DEFAULT NULL,
                `last_error` TEXT DEFAULT NULL,
                `date_creation` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `drive_file_id` (`drive_file_id`),
                KEY `last_attempt_at` (`last_attempt_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    // Hasta 2.0.2, si fallaba la eliminación en Drive de un documento purgado solo
    // quedaba su registro, que nadie reintentaba.
    RemoteDeletions::enqueueOrphans();

    $current = Config::getConfigurationValues(Settings::CONTEXT);

    $defaults = [
        'auth_mode' => '',
        'setup_step' => (string) Settings::STEP_REQUIREMENTS,
        'setup_complete' => '0',
        'oauth_client_id' => '',
        'oauth_client_secret' => '',
        'oauth_client_secret_encrypted' => '0',
        'picker_api_key' => '',
        'picker_api_key_encrypted' => '0',
        'oauth_project_number' => '',
        'oauth_refresh_token' => '',
        'oauth_refresh_token_encrypted' => '0',
        'oauth_connected_email' => '',
        'oauth_connected_at' => '',
        'oauth_last_error' => '',
        'root_folder_id' => '',
        'folder_name' => '',
        'cache_days' => (string) Settings::CACHE_DEFAULT_DAYS,
        'delete_local' => '1',
        'max_file_mb' => (string) Settings::MAX_FILE_MB_DEFAULT,
        'chunk_mb' => (string) Settings::CHUNK_MB_DEFAULT,
        'log_level' => Settings::LOG_LEVEL_DEFAULT,
        'client_email' => '',
        'service_account_json' => '',
        'service_account_encrypted' => '0',
        'last_test_at' => '',
        'last_test_ok' => '',
        'last_test_error' => '',
    ];

    // Solo se escriben las claves que faltan. Volver a guardar un secreto ya
    // almacenado haría que GLPI lo cifrara por segunda vez y quedara ilegible.
    $values = array_diff_key($defaults, $current);

    // Migración de instalaciones 1.x basadas solo en Service Account.
    $isLegacySa = !empty($current['service_account_json'])
        && !isset($current['auth_mode'])
        && !empty($current['root_folder_id']);
    if ($isLegacySa) {
        $values['auth_mode'] = Settings::AUTH_SERVICE_ACCOUNT;
        $values['setup_complete'] = '1';
        $values['setup_step'] = (string) Settings::STEP_FOLDER;
        $values['delete_local'] = '1';
        $values['cache_days'] = (string) Settings::CACHE_DEFAULT_DAYS;
    }

    if ($values !== []) {
        Config::setConfigurationValues(Settings::CONTEXT, $values);
    }

    plugin_gdrivestorage_register_cron();

    return true;
}

function plugin_gdrivestorage_register_cron(): void
{
    CronTask::Register(
        Cron::class,
        'gdrivestorage_cache_cleanup',
        HOUR_TIMESTAMP,
        [
            'mode' => CronTask::MODE_INTERNAL,
            'comment' => 'Elimina las copias locales vencidas y reintenta las eliminaciones pendientes en Google Drive',
        ]
    );
}

function plugin_gdrivestorage_uninstall()
{
    global $DB;

    $table = Mapping::TABLE;

    if ($DB->tableExists($table) && Mapping::count() > 0) {
        // GLPI ignora el valor devuelto por esta función: solo una excepción detiene
        // la desinstalación. Antes de llamarla ya quitó la tarea automática.
        plugin_gdrivestorage_register_cron();

        $message = 'No se puede desinstalar: hay documentos almacenados en Google Drive. '
            . 'Use "Migrar a local" en la configuración del plugin primero.';
        $exception = new BadRequestHttpException($message);
        $exception->setMessageToDisplay($message);
        throw $exception;
    }

    // Último intento, antes de revocar el acceso a Google.
    if ($DB->tableExists(RemoteDeletions::TABLE)) {
        try {
            RemoteDeletions::retryPending();
        } catch (Throwable $e) {
            DocumentHandler::log('Desinstalación: ' . $e->getMessage(), 'error');
        }

        $pending = RemoteDeletions::pendingFileIds();
        if ($pending !== []) {
            DocumentHandler::log(
                'Desinstalación: estos archivos de documentos ya eliminados siguen en Google Drive y deben borrarse a mano: '
                    . implode(', ', $pending),
                'error'
            );
        }
    }

    try {
        if (Settings::authMode() === Settings::AUTH_OAUTH) {
            $token = Settings::oauthRefreshToken();
            if ($token !== '') {
                OAuthManager::revoke($token);
            }
        }
    } catch (Throwable $e) {
        DocumentHandler::log('Desinstalación: no se pudo revocar el token OAuth: ' . $e->getMessage(), 'error');
    }

    if ($DB->tableExists($table)) {
        $DB->doQuery("DROP TABLE `$table`");
    }
    if ($DB->tableExists(RemoteDeletions::TABLE)) {
        $DB->doQuery('DROP TABLE `' . RemoteDeletions::TABLE . '`');
    }

    $DB->delete('glpi_configs', ['context' => Settings::CONTEXT]);
    $DB->delete('glpi_crontasks', ['itemtype' => Cron::class]);

    return true;
}
