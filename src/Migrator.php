<?php

namespace GlpiPlugin\Gdrivestorage;

use Document;
use Throwable;

final class Migrator
{
    public static function run(): array
    {
        $report = ['total' => 0, 'ok' => 0, 'failed' => []];
        $cleared = RemoteDeletions::enqueueOrphans();
        if ($cleared > 0) {
            DocumentHandler::log(
                "Migración: $cleared documentos ya no existen en GLPI; sus archivos quedan pendientes de eliminar en Drive."
            );
        }

        if (Mapping::count() === 0) {
            return $report;
        }

        $drive = DriveClient::fromSettings();

        foreach (Mapping::all() as $row) {
            $report['total']++;
            $documentId = (int) $row['documents_id'];
            $document = new Document();

            if (!$document->getFromDB($documentId)) {
                $report['failed'][] = ['id' => $documentId, 'error' => 'El documento ya no existe en GLPI.'];
                continue;
            }

            $target = DocumentHandler::localPath((string) $document->fields['filepath']);

            try {
                $sha1 = (string) ($document->fields['sha1sum'] ?? '');

                // Si el archivo vigente ya está en local no se toca.
                if (!is_file($target) || ($sha1 !== '' && sha1_file($target) !== $sha1)) {
                    $drive->downloadToFile(
                        (string) $row['drive_file_id'],
                        $target,
                        $sha1,
                        (string) ($row['md5_checksum'] ?? '')
                    );
                }

                Mapping::deleteByDocument($documentId);
                $report['ok']++;
            } catch (Throwable $e) {
                $report['failed'][] = ['id' => $documentId, 'error' => $e->getMessage()];
                DocumentHandler::log("Migración documento $documentId fallida: " . $e->getMessage());
            }
        }

        DocumentHandler::log(sprintf(
            'Migración a local finalizada: %d de %d correctos, %d fallidos.',
            $report['ok'],
            $report['total'],
            count($report['failed'])
        ));

        return $report;
    }
}
