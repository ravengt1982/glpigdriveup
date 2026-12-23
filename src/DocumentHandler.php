<?php

namespace GlpiPlugin\Gdrivestorage;

use Document;
use Throwable;
use Toolbox;

final class DocumentHandler
{
    private const LEVEL_WEIGHT = [
        'error' => 1,
        'warning' => 1,
        'info' => 2,
        'debug' => 3,
    ];

    /**
     * Tiempo que se conserva el archivo local tras subirlo, para los correos que
     * GLPI genera a continuación. Después lo elimina la tarea automática.
     */
    private const LOCAL_GRACE = HOUR_TIMESTAMP;

    public static function onDocumentAdd(Document $item): void
    {
        $documentId = (int) $item->getID();
        $filepath = (string) ($item->fields['filepath'] ?? '');

        if ($documentId <= 0 || $filepath === '' || !Settings::isConfigured()) {
            return;
        }

        if (Mapping::getByDocument($documentId) !== null) {
            return;
        }

        $localPath = self::localPath($filepath);
        if (!is_file($localPath)) {
            self::log("Documento $documentId: archivo local no encontrado ($localPath). Se conserva sin cambios.");
            return;
        }

        $size = (int) filesize($localPath);
        $limit = Settings::maxUploadBytes();
        if ($limit > 0 && $size > $limit) {
            self::log(sprintf(
                'Documento %d: el archivo (%d bytes) supera el límite configurado para Google Drive (%d bytes). Se conserva en local.',
                $documentId,
                $size,
                $limit
            ));
            return;
        }

        $remoteId = null;

        try {
            $drive = DriveClient::fromSettings();
            $fileName = (string) ($item->fields['filename'] ?? basename($filepath));
            $mime = (string) ($item->fields['mime'] ?? '');
            if ($mime === '') {
                $mime = mime_content_type($localPath) ?: '';
            }
            $mime = DriveClient::normalizeMime($mime);

            $md5 = (string) md5_file($localPath);
            $folderId = $drive->ensureYearFolder((string) date('Y'));
            $remoteId = $drive->uploadFile($localPath, $fileName, $mime, $folderId);
            self::checkUpload($drive, $remoteId, $md5, $size, $documentId);

            Mapping::insert([
                'documents_id' => $documentId,
                'drive_file_id' => $remoteId,
                'drive_folder_id' => $folderId,
                'mime_type' => $mime,
                'file_size' => $size,
                'md5_checksum' => $md5,
            ]);
        } catch (Throwable $e) {
            if ($remoteId !== null) {
                try {
                    RemoteDeletions::request($remoteId, $documentId);
                } catch (Throwable $rollbackError) {
                    self::log(
                        "Documento $documentId: no se pudo revertir la subida ($remoteId): " . $rollbackError->getMessage(),
                        'error'
                    );
                }
            }
            self::log("Documento $documentId: la subida falló, se conserva el archivo local. " . $e->getMessage(), 'error');
            return;
        }

        if (self::isFileShared($filepath, $documentId)) {
            self::log("Documento $documentId subido a Drive. Archivo local conservado porque otro documento lo comparte.");
            return;
        }

        if (!Settings::deleteLocal()) {
            self::log("Documento $documentId subido a Drive. Archivo local conservado por configuración (delete_local=0).");
            return;
        }

        Mapping::setCacheExpiry($documentId, self::graceExpiry());
        self::log("Documento $documentId subido a Drive como $remoteId. La copia local se eliminará en la próxima limpieza.");
    }

    /**
     * Si se reemplaza el archivo de un documento, la copia de Drive queda obsoleta:
     * se descarta y se sube el archivo nuevo.
     */
    public static function onDocumentUpdate(Document $item): void
    {
        if (!in_array('filepath', $item->updates, true)) {
            return;
        }

        $documentId = (int) $item->getID();
        $mapping = Mapping::getByDocument($documentId);

        if ($mapping !== null) {
            // Primero el mapeo: desde aquí el archivo local nuevo es el único válido.
            Mapping::deleteByDocument($documentId);

            RemoteDeletions::request((string) $mapping['drive_file_id'], $documentId);
        }

        self::onDocumentAdd($item);
    }

    /**
     * Recupera de Drive el archivo de un documento si no está en local, o prolonga su copia temporal.
     */
    public static function ensureLocalCopy(int $documentId): void
    {
        $mapping = Mapping::getByDocument($documentId);
        $document = new Document();
        if ($mapping === null || !$document->getFromDB($documentId)) {
            return;
        }

        $expiry = self::graceExpiry();
        $localPath = self::localPath((string) $document->fields['filepath']);

        if (self::isIntact($localPath, $document)) {
            if (!empty($mapping['cache_expires_at']) && $mapping['cache_expires_at'] < $expiry) {
                Mapping::setCacheExpiry($documentId, $expiry);
            }
            return;
        }

        try {
            DriveClient::fromSettings()->downloadToFile(
                (string) $mapping['drive_file_id'],
                $localPath,
                (string) ($document->fields['sha1sum'] ?? ''),
                (string) ($mapping['md5_checksum'] ?? '')
            );
            Mapping::setCacheExpiry($documentId, $expiry);
        } catch (Throwable $e) {
            self::log("Documento $documentId: no se pudo recuperar de Drive para un correo. " . $e->getMessage(), 'error');
        }
    }

    private static function graceExpiry(): string
    {
        return date('Y-m-d H:i:s', time() + self::LOCAL_GRACE);
    }

    public static function onDocumentPurge(Document $item): void
    {
        $documentId = (int) $item->getID();
        $mapping = Mapping::getByDocument($documentId);

        if ($mapping === null) {
            return;
        }

        RemoteDeletions::request((string) $mapping['drive_file_id'], $documentId);
        Mapping::deleteByDocument($documentId);

        $filepath = (string) ($item->fields['filepath'] ?? '');
        if (
            $filepath !== ''
            && is_file(self::localPath($filepath))
            && !self::isFileShared($filepath, $documentId)
        ) {
            @unlink(self::localPath($filepath));
        }
    }

    /**
     * Descarta la subida si Drive guardó otro contenido. Si no se puede consultar se da
     * por buena: la tarea automática vuelve a comprobarla antes de borrar el archivo local.
     */
    private static function checkUpload(DriveClient $drive, string $remoteId, string $md5, int $size, int $documentId): void
    {
        try {
            $remote = $drive->fileState($remoteId);
        } catch (Throwable $e) {
            self::log("Documento $documentId: no se pudo comprobar la copia de Drive tras subirla. " . $e->getMessage(), 'warning');
            return;
        }

        if (
            $remote === null
            || ($remote['size'] !== null && $remote['size'] !== $size)
            || ($remote['md5'] !== '' && !hash_equals($md5, $remote['md5']))
        ) {
            throw new IntegrityException('La copia guardada en Google Drive no coincide con el archivo original.');
        }
    }

    /**
     * Indica si el archivo local existe y es el que GLPI registró para el documento.
     */
    public static function isIntact(string $localPath, Document $document): bool
    {
        if (!is_file($localPath)) {
            return false;
        }

        $sha1 = strtolower((string) ($document->fields['sha1sum'] ?? ''));

        return $sha1 === '' || hash_equals($sha1, (string) sha1_file($localPath));
    }

    public static function localPath(string $filepath): string
    {
        return GLPI_DOC_DIR . '/' . $filepath;
    }

    public static function isFileShared(string $filepath, int $documentId): bool
    {
        return countElementsInTable('glpi_documents', [
            'filepath' => $filepath,
            'id' => ['!=', $documentId],
        ]) > 0;
    }

    public static function log(string $message, string $level = 'info'): void
    {
        $configured = Settings::logLevel();
        $weight = self::LEVEL_WEIGHT[$level] ?? self::LEVEL_WEIGHT['info'];
        $threshold = self::LEVEL_WEIGHT[$configured] ?? self::LEVEL_WEIGHT['info'];

        if ($weight > $threshold) {
            return;
        }

        Toolbox::logInFile(
            'gdrivestorage',
            '[' . date('Y-m-d H:i:s') . "] [$level] " . $message . PHP_EOL
        );
    }
}
