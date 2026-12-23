<?php

namespace GlpiPlugin\Gdrivestorage;

use Document;
use Throwable;
use Toolbox;

final class DocumentHandler
{
    private const LEVEL_WEIGHT = [
        'error' => 1,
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

        $drive = null;
        $remoteId = null;

        try {
            $drive = DriveClient::fromSettings();
            $fileName = (string) ($item->fields['filename'] ?? basename($filepath));
            $mime = (string) ($item->fields['mime'] ?? '');
            if ($mime === '') {
                $mime = mime_content_type($localPath) ?: 'application/octet-stream';
            }

            $md5 = md5_file($localPath);
            $folderId = $drive->ensureYearFolder((string) date('Y'));
            $remoteId = $drive->uploadFile($localPath, $fileName, $mime, $folderId);

            Mapping::insert([
                'documents_id' => $documentId,
                'drive_file_id' => $remoteId,
                'drive_folder_id' => $folderId,
                'mime_type' => $mime,
                'file_size' => $size,
                'md5_checksum' => $md5,
            ]);
        } catch (Throwable $e) {
            if ($drive !== null && $remoteId !== null) {
                try {
                    $drive->deleteFile($remoteId);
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

            $oldRemoteId = (string) $mapping['drive_file_id'];
            try {
                DriveClient::fromSettings()->deleteFile($oldRemoteId);
            } catch (Throwable $e) {
                self::log(
                    "Documento $documentId: archivo reemplazado, pero no se pudo eliminar la versión anterior en Drive ($oldRemoteId). "
                        . $e->getMessage(),
                    'error'
                );
            }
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

        if (is_file($localPath)) {
            if (!empty($mapping['cache_expires_at']) && $mapping['cache_expires_at'] < $expiry) {
                Mapping::setCacheExpiry($documentId, $expiry);
            }
            return;
        }

        try {
            DriveClient::fromSettings()->downloadToFile(
                (string) $mapping['drive_file_id'],
                $localPath,
                (string) ($document->fields['sha1sum'] ?? '')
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

        try {
            DriveClient::fromSettings()->deleteFile((string) $mapping['drive_file_id']);
        } catch (Throwable $e) {
            self::log(
                "Documento $documentId: no se pudo eliminar en Drive, se conserva el mapeo para reintentar. " . $e->getMessage(),
                'error'
            );
            return;
        }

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
