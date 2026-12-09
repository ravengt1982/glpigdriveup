<?php

include('../../../inc/includes.php');

use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\DriveClient;
use GlpiPlugin\Gdrivestorage\Mapping;
use GlpiPlugin\Gdrivestorage\Migrator;
use GlpiPlugin\Gdrivestorage\Settings;
use Glpi\Application\View\TemplateRenderer;

Session::checkRight('config', UPDATE);

$formUrl = $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/config.form.php';

if (!empty($_POST)) {
    Session::checkCSRF($_POST);
    $action = (string) ($_POST['action'] ?? '');

    try {
        switch ($action) {
            case 'save':
                Settings::saveSettings(
                    trim((string) ($_POST['root_folder_id'] ?? '')),
                    (int) ($_POST['cache_days'] ?? 0)
                );
                $json = Settings::uploadedServiceAccountJson();
                if ($json !== null) {
                    Settings::saveServiceAccount($json);
                }
                Session::addMessageAfterRedirect(__('Configuración guardada.', 'gdrivestorage'), false, INFO);
                break;

            case 'test':
                $drive = DriveClient::fromSettings();
                if ($drive->testConnection()) {
                    Session::addMessageAfterRedirect(
                        __('Conexión correcta con la Unidad compartida.', 'gdrivestorage'),
                        false,
                        INFO
                    );
                } else {
                    Session::addMessageAfterRedirect(
                        __('Falló la conexión: ', 'gdrivestorage') . $drive->getLastError(),
                        false,
                        ERROR
                    );
                }
                break;

            case 'migrate':
                $report = Migrator::run();
                $message = sprintf(
                    __('Migración finalizada: %1$d de %2$d documentos devueltos a local. Fallidos: %3$d.', 'gdrivestorage'),
                    $report['ok'],
                    $report['total'],
                    count($report['failed'])
                );
                foreach ($report['failed'] as $failure) {
                    $message .= ' [' . $failure['id'] . ': ' . $failure['error'] . ']';
                }
                Session::addMessageAfterRedirect($message, false, empty($report['failed']) ? INFO : WARNING);
                break;

            default:
                Session::addMessageAfterRedirect(__('Acción no válida.', 'gdrivestorage'), false, ERROR);
        }
    } catch (Throwable $e) {
        DocumentHandler::log('Configuración: ' . $e->getMessage());
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }

    Html::redirect($formUrl);
}

Html::header(__('GDrive Storage', 'gdrivestorage'), $_SERVER['PHP_SELF'], 'config', 'plugins');

TemplateRenderer::getInstance()->display('@gdrivestorage/config.html.twig', [
    'form_url' => $formUrl,
    'csrf_token' => Session::getNewCSRFToken(),
    'settings' => Settings::all(),
    'cache_min' => Settings::CACHE_MIN_DAYS,
    'cache_max' => Settings::CACHE_MAX_DAYS,
    'pending_documents' => Mapping::count(),
]);

Html::footer();
