<?php

namespace GlpiPlugin\Gdrivestorage;

use Document;
use Throwable;
use Toolbox;

final class DocumentHandler
{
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
            $size = (int) filesize($localPath);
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
                    self::log("Documento $documentId: no se pudo revertir la subida ($remoteId): " . $rollbackError->getMessage());
                }
            }
            self::log("Documento $documentId: la subida falló, se conserva el archivo local. " . $e->getMessage());
            return;
        }

        if (self::isFileShared($filepath, $documentId)) {
            self::log("Documento $documentId subido a Drive. Archivo local conservado porque otro documento lo comparte.");
            return;
        }

        if (!@unlink($localPath)) {
            self::log("Documento $documentId subido a Drive, pero no se pudo eliminar el archivo local $localPath.");
        }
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
            self::log("Documento $documentId: no se pudo eliminar en Drive, se conserva el mapeo para reintentar. " . $e->getMessage());
            return;
        }

        Mapping::deleteByDocument($documentId);

        $filepath = (string) ($item->fields['filepath'] ?? '');
        if ($filepath !== '' && is_file(self::localPath($filepath)) && !self::isFileShared($filepath, $documentId)) {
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

    public static function log(string $message): void
    {
        Toolbox::logInFile('gdrivestorage', '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
    }
}
