<?php

use GlpiPlugin\Gdrivestorage\Cron;
use GlpiPlugin\Gdrivestorage\Mapping;
use GlpiPlugin\Gdrivestorage\Settings;

function plugin_gdrivestorage_install()
{
    global $DB;

    $table = Mapping::TABLE;

    if (!$DB->tableExists($table)) {
        $DB->doQueryOrDie(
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "create table $table"
        );
    }

    $current = Config::getConfigurationValues(Settings::CONTEXT);
    Config::setConfigurationValues(Settings::CONTEXT, [
        'root_folder_id' => (string) ($current['root_folder_id'] ?? ''),
        'cache_days' => (string) ($current['cache_days'] ?? Settings::CACHE_DEFAULT_DAYS),
        'client_email' => (string) ($current['client_email'] ?? ''),
        'service_account_json' => (string) ($current['service_account_json'] ?? ''),
        'service_account_encrypted' => (string) ($current['service_account_encrypted'] ?? '0'),
    ]);

    CronTask::Register(
        Cron::class,
        'gdrivestorage_cache_cleanup',
        DAY_TIMESTAMP,
        [
            'mode' => CronTask::MODE_INTERNAL,
            'comment' => 'Elimina las copias locales de caché vencidas de GDrive Storage',
        ]
    );

    return true;
}

function plugin_gdrivestorage_uninstall()
{
    global $DB;

    $table = Mapping::TABLE;

    if ($DB->tableExists($table) && Mapping::count() > 0) {
        Session::addMessageAfterRedirect(
            'No se puede desinstalar: hay documentos almacenados en Google Drive. Use "Migrar a local" en la configuración del plugin primero.',
            false,
            ERROR
        );
        return false;
    }

    if ($DB->tableExists($table)) {
        $DB->doQueryOrDie("DROP TABLE `$table`", "drop table $table");
    }

    $DB->delete('glpi_configs', ['context' => Settings::CONTEXT]);
    $DB->delete('glpi_crontasks', ['itemtype' => Cron::class]);

    return true;
}
