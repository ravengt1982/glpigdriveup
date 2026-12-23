<?php

namespace GlpiPlugin\Gdrivestorage;

use CronTask;
use Document;

final class Cron
{
    public static function cronGdrivestorage_cache_cleanup(CronTask $task): int
    {
        $now = date('Y-m-d H:i:s');
        $processed = 0;
        $neededByMail = MailDocuments::pendingDocumentIds();

        foreach (Mapping::expiredCache($now) as $row) {
            $documentId = (int) $row['documents_id'];

            // Un correo en cola todavía necesita el archivo: se revisa en la próxima ejecución.
            if (isset($neededByMail[$documentId])) {
                continue;
            }

            $document = new Document();

            if ($document->getFromDB($documentId)) {
                $filepath = (string) $document->fields['filepath'];
                $localPath = DocumentHandler::localPath($filepath);

                // Solo se borra si la copia de Drive es de este mismo contenido.
                if (
                    is_file($localPath)
                    && !DocumentHandler::isFileShared($filepath, $documentId)
                    && md5_file($localPath) === (string) $row['md5_checksum']
                ) {
                    @unlink($localPath);
                }
            }

            Mapping::setCacheExpiry($documentId, null);
            $processed++;
        }

        $task->setVolume($processed);

        return $processed > 0 ? 1 : 0;
    }
}
