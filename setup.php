<?php

/**
 * GDrive Storage - almacenamiento de documentos de GLPI en Google Drive.
 */

define('PLUGIN_GDRIVESTORAGE_VERSION', '1.0.0');
define('PLUGIN_GDRIVESTORAGE_MIN_GLPI', '10.0.0');
define('PLUGIN_GDRIVESTORAGE_MAX_GLPI', '12.9.99');

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

function plugin_init_gdrivestorage()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['gdrivestorage'] = true;

    if (!plugin_gdrivestorage_check_prerequisites(false)) {
        return;
    }

    $PLUGIN_HOOKS['item_add']['gdrivestorage'] = [
        'Document' => ['GlpiPlugin\Gdrivestorage\DocumentHandler', 'onDocumentAdd'],
    ];
    $PLUGIN_HOOKS['item_purge']['gdrivestorage'] = [
        'Document' => ['GlpiPlugin\Gdrivestorage\DocumentHandler', 'onDocumentPurge'],
    ];
    $PLUGIN_HOOKS['config_page']['gdrivestorage'] = 'front/config.form.php';
}

function plugin_version_gdrivestorage()
{
    return [
        'name' => 'GDrive Storage',
        'version' => PLUGIN_GDRIVESTORAGE_VERSION,
        'author' => 'SARLATAM',
        'license' => 'GPLv2+',
        'homepage' => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GDRIVESTORAGE_MIN_GLPI,
                'max' => PLUGIN_GDRIVESTORAGE_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.1',
            ],
        ],
    ];
}

function plugin_gdrivestorage_check_prerequisites($verbose = true)
{
    $errors = [];

    if (
        version_compare(GLPI_VERSION, PLUGIN_GDRIVESTORAGE_MIN_GLPI, '<')
        || version_compare(GLPI_VERSION, PLUGIN_GDRIVESTORAGE_MAX_GLPI, '>')
    ) {
        $errors[] = sprintf(
            'GDrive Storage requiere GLPI entre %1$s y %2$s.',
            PLUGIN_GDRIVESTORAGE_MIN_GLPI,
            PLUGIN_GDRIVESTORAGE_MAX_GLPI
        );
    }

    if (version_compare(PHP_VERSION, '8.1.0', '<')) {
        $errors[] = 'GDrive Storage requiere PHP 8.1 o superior.';
    }

    if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
        $errors[] = 'Ejecute "composer install" dentro del directorio del plugin.';
    }

    if ($errors === []) {
        return true;
    }

    if ($verbose) {
        foreach ($errors as $error) {
            echo '<p>' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</p>';
        }
    }

    return false;
}

function plugin_gdrivestorage_check_config($verbose = false)
{
    return true;
}
