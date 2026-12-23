<?php

include('../../../inc/includes.php');

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\HttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\DriveClient;
use GlpiPlugin\Gdrivestorage\IntegrityException;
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

// Como GLPI, un archivo que no coincide con la suma registrada no se entrega.
$isIntact = DocumentHandler::isIntact($localPath, $document);

if (!$isIntact && $mapping === null) {
    if (is_file($localPath)) {
        $exception = new HttpException(500);
        $exception->setMessageToDisplay(__('File is altered (bad checksum)'));
        throw $exception;
    }
    $exception = new NotFoundHttpException();
    $exception->setMessageToDisplay(sprintf(__('File %s not found.'), $fileName));
    throw $exception;
}

$temporary = null;
$handle = false;

try {
    if (!$isIntact) {
        $cacheDays = Settings::cacheDays();
        $directory = dirname($localPath);
        $useCache = $cacheDays > 0 && (is_dir($directory) || @mkdir($directory, 0755, true)) && is_writable($directory);
        if (!$useCache) {
            $temporary = GLPI_TMP_DIR . '/gdrivestorage_' . bin2hex(random_bytes(12));
        }

        // Se verifica completo antes de enviar nada: después ya no se podría avisar del error.
        DriveClient::fromSettings()->downloadToFile(
            (string) $mapping['drive_file_id'],
            $temporary ?? $localPath,
            (string) ($document->fields['sha1sum'] ?? ''),
            (string) ($mapping['md5_checksum'] ?? '')
        );

        if ($useCache) {
            Mapping::setCacheExpiry($documentId, date('Y-m-d H:i:s', time() + $cacheDays * DAY_TIMESTAMP));
        }
    }

    $handle = fopen($temporary ?? $localPath, 'rb');
    if ($handle === false) {
        throw new RuntimeException('No se pudo abrir el archivo descargado.');
    }
} catch (Throwable $e) {
    $isAltered = $e instanceof IntegrityException;
    DocumentHandler::log("Descarga documento $documentId fallida: " . $e->getMessage(), 'error');
    http_response_code($isAltered ? 500 : 503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $isAltered
        ? 'La copia de este documento en Google Drive fue modificada o está dañada, por eso no se entrega. Avise al administrador.'
        : 'El documento no está disponible temporalmente. Intente más tarde.';
    exit;
} finally {
    // En Linux el archivo ya abierto se puede seguir leyendo, y así no queda en disco si se cancela la descarga.
    if ($temporary !== null && is_file($temporary)) {
        @unlink($temporary);
    }
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
DriveClient::sendHeaders($mime, $fileName, (int) fstat($handle)['size']);
fpassthru($handle);
fclose($handle);
if ($temporary !== null && is_file($temporary)) {
    @unlink($temporary);
}

exit;
