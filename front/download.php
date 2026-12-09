<?php

include('../../../inc/includes.php');

use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\DriveClient;
use GlpiPlugin\Gdrivestorage\Mapping;
use GlpiPlugin\Gdrivestorage\Settings;

Session::checkLoginUser();

$documentId = (int) ($_GET['docid'] ?? 0);
$document = new Document();

if ($documentId <= 0 || !$document->getFromDB($documentId)) {
    Html::displayNotFoundError();
}

if (!$document->canViewFile()) {
    Html::displayRightError();
}

$filepath = (string) $document->fields['filepath'];
$fileName = (string) ($document->fields['filename'] ?? basename($filepath));
$localPath = DocumentHandler::localPath($filepath);
$mapping = Mapping::getByDocument($documentId);
$now = date('Y-m-d H:i:s');

$mime = (string) ($document->fields['mime'] ?? '');
if ($mapping !== null && !empty($mapping['mime_type'])) {
    $mime = (string) $mapping['mime_type'];
}
if ($mime === '') {
    $mime = 'application/octet-stream';
}

$cacheValid = $mapping === null
    || empty($mapping['cache_expires_at'])
    || $mapping['cache_expires_at'] >= $now;

if (is_file($localPath) && $cacheValid) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    DriveClient::sendHeaders($mime, $fileName, (int) filesize($localPath));
    readfile($localPath);
    exit;
}

if ($mapping === null) {
    Html::displayNotFoundError();
}

try {
    $drive = DriveClient::fromSettings();
    $cachePath = null;
    $cacheDays = Settings::all()['cache_days'];

    if ($cacheDays > 0) {
        $cachePath = $localPath;
    }

    $drive->streamFile((string) $mapping['drive_file_id'], $fileName, $mime, $cachePath);

    if ($cachePath !== null && is_file($cachePath)) {
        Mapping::setCacheExpiry($documentId, date('Y-m-d H:i:s', time() + $cacheDays * DAY_TIMESTAMP));
    }
} catch (Throwable $e) {
    DocumentHandler::log("Descarga documento $documentId fallida: " . $e->getMessage());
    http_response_code(503);
    echo 'El documento no está disponible temporalmente. Intente más tarde.';
}

exit;
