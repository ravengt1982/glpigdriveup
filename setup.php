<?php

/**
 * GDrive Storage - almacenamiento de documentos de GLPI en Google Drive.
 */

define('PLUGIN_GDRIVESTORAGE_VERSION', '2.0.2');
define('PLUGIN_GDRIVESTORAGE_MIN_GLPI', '12.0.0');
define('PLUGIN_GDRIVESTORAGE_MAX_GLPI', '12.0.99');

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

/**
 * GLPI la ejecuta antes de iniciar la sesión.
 */
function plugin_gdrivestorage_boot()
{
    // El regreso desde Google llega sin la cookie de sesión si samesite es Strict. Sin
    // esto GLPI crearía una sesión nueva que reemplaza la del administrador.
    \Glpi\Http\SessionManager::registerPluginStatelessPath(
        'gdrivestorage',
        '#^/front/oauth\.callback\.php$#'
    );
}

function plugin_init_gdrivestorage()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['gdrivestorage'] = true;

    // Secretos gestionados por el plugin: GLPI los cifra con GLPIKey al guardarlos
    // y los migra automáticamente si se rota la clave.
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::SECURED_CONFIGS]['gdrivestorage'] = [
        'oauth_client_secret',
        'picker_api_key',
        'oauth_refresh_token',
        'service_account_json',
    ];

    if (!plugin_gdrivestorage_check_prerequisites(false)) {
        return;
    }

    $PLUGIN_HOOKS['item_add']['gdrivestorage'] = [
        'Document' => ['GlpiPlugin\Gdrivestorage\DocumentHandler', 'onDocumentAdd'],
        'QueuedNotification' => ['GlpiPlugin\Gdrivestorage\MailDocuments', 'onQueuedNotification'],
    ];
    $PLUGIN_HOOKS['item_update']['gdrivestorage'] = [
        'Document' => ['GlpiPlugin\Gdrivestorage\DocumentHandler', 'onDocumentUpdate'],
        'QueuedNotification' => ['GlpiPlugin\Gdrivestorage\MailDocuments', 'onQueuedNotification'],
    ];
    $PLUGIN_HOOKS['item_purge']['gdrivestorage'] = [
        'Document' => ['GlpiPlugin\Gdrivestorage\DocumentHandler', 'onDocumentPurge'],
    ];
    $PLUGIN_HOOKS['config_page']['gdrivestorage'] = 'front/config.form.php';

    // GLPI sirve los archivos estáticos desde public/, sin ese prefijo en la URL.
    $PLUGIN_HOOKS['add_javascript']['gdrivestorage'] = ['js/rewrite.js'];
    $PLUGIN_HOOKS['add_javascript_anonymous_page']['gdrivestorage'] = ['js/rewrite.js'];

    // Igual que front/document.send.php: admite visitantes sin sesión (FAQ pública).
    // front/download.php decide el acceso con Document::canViewFile().
    \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
        'gdrivestorage',
        '#^/front/download\.php$#',
        \Glpi\Http\Firewall::STRATEGY_NO_CHECK
    );
}

function plugin_version_gdrivestorage()
{
    return [
        'name' => 'GDrive Storage',
        'version' => PLUGIN_GDRIVESTORAGE_VERSION,
        'author' => 'SARLATAM',
        'license' => 'GPLv2+',
        'homepage' => 'https://github.com/ravengt1982/glpigdriveup',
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
        $errors[] = 'Ejecute "composer install" dentro del directorio del plugin o use el paquete ZIP con vendor/.';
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
