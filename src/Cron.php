<?php

namespace GlpiPlugin\Gdrivestorage;

use CronTask;
use Document;
use Throwable;

final class Cron
{
    /** Con tantos fallos seguidos se supone que Google no responde y se espera a la próxima ejecución. */
    private const MAX_CONSECUTIVE_FAILURES = 3;

    public static function cronGdrivestorage_cache_cleanup(CronTask $task): int
    {
        $processed = self::cleanLocalCopies();

        try {
            $processed += RemoteDeletions::retryPending();
        } catch (Throwable $e) {
            DocumentHandler::log('No se pudieron reintentar las eliminaciones en Drive: ' . $e->getMessage(), 'error');
        }

        $task->setVolume($processed);

        return $processed > 0 ? 1 : 0;
    }

    private static function cleanLocalCopies(): int
    {
        $processed = 0;
        $consecutiveFailures = 0;
        $drive = null;
        $neededByMail = MailDocuments::pendingDocumentIds();

        foreach (Mapping::expiredCache(date('Y-m-d H:i:s')) as $row) {
            $documentId = (int) $row['documents_id'];

            // Un correo en cola todavía necesita el archivo: se revisa en la próxima ejecución.
            if (isset($neededByMail[$documentId])) {
                continue;
            }

            $document = new Document();
            $localPath = '';
            if ($document->getFromDB($documentId)) {
                $filepath = (string) $document->fields['filepath'];
                if (!DocumentHandler::isFileShared($filepath, $documentId)) {
                    $localPath = DocumentHandler::localPath($filepath);
                }
            }

            if ($localPath !== '' && is_file($localPath)) {
                try {
                    $drive ??= DriveClient::fromSettings();
                    $remote = $drive->fileState((string) $row['drive_file_id']);
                    $consecutiveFailures = 0;
                } catch (Throwable $e) {
                    DocumentHandler::log(
                        "Documento $documentId: se conserva el archivo local porque no se pudo comprobar la copia de Drive. "
                            . $e->getMessage(),
                        'error'
                    );
                    if (++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        break;
                    }
                    continue;
                }

                $localMd5 = (string) md5_file($localPath);
                $expectedMd5 = strtolower((string) $row['md5_checksum']) ?: $localMd5;

                if (!self::isGoodCopy($remote, $expectedMd5, $row['file_size'])) {
                    DocumentHandler::log(
                        "Documento $documentId: la copia de Drive ({$row['drive_file_id']}) no existe o no coincide con el original."
                            . ' Se conserva el archivo local y se volverá a comprobar mañana.',
                        'error'
                    );
                    Mapping::setCacheExpiry($documentId, date('Y-m-d H:i:s', time() + DAY_TIMESTAMP));
                    continue;
                }

                // Una caché dañada también se borra, pero nunca un archivo vigente que Drive no tenga.
                if (
                    $localMd5 === $expectedMd5
                    || !DocumentHandler::isIntact($localPath, $document)
                ) {
                    @unlink($localPath);
                }
            }

            Mapping::setCacheExpiry($documentId, null);
            $processed++;
        }

        return $processed;
    }

    private static function isGoodCopy(?array $remote, string $md5, int|string|null $size): bool
    {
        return $remote !== null
            && hash_equals($md5, $remote['md5'])
            && ($size === null || $remote['size'] === null || $remote['size'] === (int) $size);
    }
}
