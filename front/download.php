<?php

include('../../../inc/includes.php');

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\DriveClient;
use GlpiPlugin\Gdrivestorage\Mapping;
use GlpiPlugin\Gdrivestorage\Settings;

$documentId = (int) ($_GET['docid'] ?? 0);
$document = new Document();

if ($documentId <= 0 || !$document->getFromDB($documentId)) {
    $exception = new NotFoundHttpException();
    $exception->setMessageToDisplay(__('Unknown file'));
    throw $exception;
}

// Permisos nativos de GLPI: incluye itemtype/items_id y criterios legacy de $_GET.
if (!$document->canViewFile($_GET)) {
    $exception = new AccessDeniedHttpException();
    $exception->setMessageToDisplay(__('Unauthorized access to this file'));
    throw $exception;
}

$filepath = (string) $document->fields['filepath'];
$fileName = (string) ($document->fields['filename'] ?? basename($filepath));
$localPath = DocumentHandler::localPath($filepath);
$mapping = Mapping::getByDocument($documentId);

$mime = (string) ($document->fields['mime'] ?? '');
if ($mapping !== null && !empty($mapping['mime_type'])) {
    $mime = (string) $mapping['mime_type'];
}
if ($mime === '') {
    $mime = 'application/octet-stream';
}

// La ruta local depende del contenido del archivo: si existe, es siempre el vigente.
if (is_file($localPath)) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    DriveClient::sendHeaders($mime, $fileName, (int) filesize($localPath));
    readfile($localPath);
    exit;
}

if ($mapping === null) {
    $exception = new NotFoundHttpException();
    $exception->setMessageToDisplay(sprintf(__('File %s not found.'), $fileName));
    throw $exception;
}

try {
    $drive = DriveClient::fromSettings();
    $cacheDays = Settings::cacheDays();
    $cachePath = $cacheDays > 0 ? $localPath : null;

    $drive->streamFile((string) $mapping['drive_file_id'], $fileName, $mime, $cachePath);

    if ($cachePath !== null && is_file($cachePath)) {
        Mapping::setCacheExpiry($documentId, date('Y-m-d H:i:s', time() + $cacheDays * DAY_TIMESTAMP));
    }
} catch (Throwable $e) {
    DocumentHandler::log("Descarga documento $documentId fallida: " . $e->getMessage(), 'error');
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo 'El documento no está disponible temporalmente. Intente más tarde.';
}

exit;
