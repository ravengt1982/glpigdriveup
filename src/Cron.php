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

        foreach (Mapping::expiredCache($now) as $row) {
            $documentId = (int) $row['documents_id'];
            $document = new Document();

            if ($document->getFromDB($documentId)) {
                $filepath = (string) $document->fields['filepath'];
                $localPath = DocumentHandler::localPath($filepath);

                if (is_file($localPath) && !DocumentHandler::isFileShared($filepath, $documentId)) {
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
