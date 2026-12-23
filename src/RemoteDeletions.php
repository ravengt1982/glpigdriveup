<?php

namespace GlpiPlugin\Gdrivestorage;

use Document;
use Throwable;

/**
 * Archivos que GLPI ya no usa y que todavía deben eliminarse de Google Drive.
 */
final class RemoteDeletions
{
    public const TABLE = 'glpi_plugin_gdrivestorage_deletions';

    private const BATCH = 200;

    /** Con tantos fallos seguidos se supone que Google no responde y se espera a la próxima ejecución. */
    private const MAX_CONSECUTIVE_FAILURES = 3;

    /**
     * Elimina el archivo de Drive. Si no se puede ahora, queda pendiente para la tarea automática.
     */
    public static function request(string $driveFileId, int $documentId): void
    {
        // Se registra antes de llamar a Google, para no perderlo si la petición se interrumpe.
        try {
            self::enqueue($driveFileId, $documentId);
        } catch (Throwable $e) {
            DocumentHandler::log(
                "Documento $documentId: no se pudo registrar la eliminación pendiente ($driveFileId). " . $e->getMessage(),
                'error'
            );
        }

        try {
            self::delete(DriveClient::fromSettings(), $driveFileId, $documentId);
        } catch (Throwable $e) {
            self::markFailure($driveFileId, $e->getMessage());
            DocumentHandler::log(
                "Documento $documentId: no se pudo eliminar en Drive ($driveFileId); se reintentará automáticamente. "
                    . $e->getMessage(),
                'error'
            );
        }
    }

    /**
     * Pasa a la cola los registros de documentos que ya no existen en GLPI.
     */
    public static function enqueueOrphans(): int
    {
        global $DB;

        $orphans = $DB->request([
            'SELECT' => [Mapping::TABLE . '.documents_id', Mapping::TABLE . '.drive_file_id'],
            'FROM' => Mapping::TABLE,
            'LEFT JOIN' => [
                Document::getTable() => [
                    'ON' => [
                        Mapping::TABLE => 'documents_id',
                        Document::getTable() => 'id',
                    ],
                ],
            ],
            'WHERE' => [Document::getTable() . '.id' => null],
        ]);

        $count = 0;
        foreach ($orphans as $row) {
            self::enqueue((string) $row['drive_file_id'], (int) $row['documents_id']);
            Mapping::deleteByDocument((int) $row['documents_id']);
            $count++;
        }

        return $count;
    }

    /**
     * Reintenta las eliminaciones pendientes, empezando por las que llevan más tiempo sin intentarse.
     *
     * @return int cantidad de archivos resueltos
     */
    public static function retryPending(): int
    {
        global $DB;

        if (self::count() === 0 || !Settings::isProvisioned()) {
            return 0;
        }

        $rows = iterator_to_array($DB->request([
            'FROM' => self::TABLE,
            'ORDER' => ['last_attempt_at ASC', 'id ASC'],
            'LIMIT' => self::BATCH,
        ]), false);

        $drive = DriveClient::fromSettings();
        $done = 0;
        $consecutiveFailures = 0;

        foreach ($rows as $row) {
            $driveFileId = (string) $row['drive_file_id'];
            $documentId = (int) $row['documents_id'];

            try {
                self::delete($drive, $driveFileId, $documentId);
                $done++;
                $consecutiveFailures = 0;
            } catch (Throwable $e) {
                self::markFailure($driveFileId, $e->getMessage());
                DocumentHandler::log(
                    "Documento $documentId: sigue pendiente su eliminación en Drive ($driveFileId). " . $e->getMessage(),
                    'error'
                );
                if (++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    break;
                }
            }
        }

        return $done;
    }

    public static function count(): int
    {
        return countElementsInTable(self::TABLE);
    }

    public static function lastError(): string
    {
        global $DB;

        $rows = $DB->request([
            'SELECT' => ['last_error'],
            'FROM' => self::TABLE,
            'WHERE' => ['NOT' => ['last_error' => null]],
            'ORDER' => ['last_attempt_at DESC'],
            'LIMIT' => 1,
        ]);
        foreach ($rows as $row) {
            return (string) $row['last_error'];
        }

        return '';
    }

    /**
     * @return string[]
     */
    public static function pendingFileIds(): array
    {
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => ['drive_file_id'], 'FROM' => self::TABLE]) as $row) {
            $ids[] = (string) $row['drive_file_id'];
        }

        return $ids;
    }

    private static function enqueue(string $driveFileId, int $documentId): void
    {
        global $DB;

        $DB->updateOrInsert(
            self::TABLE,
            ['documents_id' => $documentId],
            ['drive_file_id' => $driveFileId]
        );
    }

    private static function delete(DriveClient $drive, string $driveFileId, int $documentId): void
    {
        global $DB;

        if (!$drive->deleteFile($driveFileId)) {
            // Drive responde igual si el archivo no existe o si la cuenta conectada no puede verlo.
            DocumentHandler::log(
                "Documento $documentId: Drive no encontró el archivo $driveFileId al eliminarlo. Si cambió la cuenta de Google"
                    . ' conectada, puede seguir en la cuenta anterior y habría que borrarlo a mano.',
                'warning'
            );
        }

        $DB->delete(self::TABLE, ['drive_file_id' => $driveFileId]);
    }

    private static function markFailure(string $driveFileId, string $error): void
    {
        global $DB;

        $DB->update(
            self::TABLE,
            ['last_attempt_at' => date('Y-m-d H:i:s'), 'last_error' => mb_substr($error, 0, 1000)],
            ['drive_file_id' => $driveFileId]
        );
    }
}
