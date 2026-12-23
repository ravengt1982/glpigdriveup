<?php

namespace GlpiPlugin\Gdrivestorage;

use CommonDBTM;
use CommonITILObject;
use Document;
use Document_Item;
use GLPIKey;
use Notification_NotificationTemplate;
use NotificationSetting;
use QueuedNotification;
use Throwable;

/**
 * Garantiza que los archivos que GLPI adjunta o incrusta en un correo existan en
 * local cuando se envía la cola: GLPI los lee directamente de GLPI_DOC_DIR.
 */
final class MailDocuments
{
    /**
     * Se ejecuta al encolar un correo y tras cada intento de envío fallido.
     */
    public static function onQueuedNotification(QueuedNotification $item): void
    {
        try {
            if ((int) ($item->fields['is_deleted'] ?? 0) === 1) {
                return;
            }

            foreach (self::documentIds($item->fields) as $documentId) {
                DocumentHandler::ensureLocalCopy($documentId);
            }
        } catch (Throwable $e) {
            // Un fallo aquí no debe impedir que GLPI encole la notificación.
            DocumentHandler::log('Correo: no se pudieron preparar los adjuntos: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * Documentos que necesitan los correos pendientes de envío.
     *
     * @return array<int, true>
     */
    public static function pendingDocumentIds(): array
    {
        global $DB;

        $ids = [];
        $pending = $DB->request([
            'FROM' => QueuedNotification::getTable(),
            'WHERE' => [
                'is_deleted' => 0,
                'mode' => Notification_NotificationTemplate::MODE_MAIL,
            ],
        ]);
        foreach ($pending as $row) {
            foreach (self::documentIds($row) as $documentId) {
                $ids[$documentId] = true;
            }
        }

        return $ids;
    }

    /**
     * Reproduce la selección de NotificationEventMailing::send() sin filtrar por
     * permisos: solo decide qué archivos deben estar en disco, no qué se envía.
     *
     * @return int[]
     */
    private static function documentIds(array $fields): array
    {
        global $DB;

        if (($fields['mode'] ?? '') !== Notification_NotificationTemplate::MODE_MAIL) {
            return [];
        }

        $html = (string) ($fields['body_html'] ?? '');
        if ($html !== '' && !empty($fields['is_body_encrypted'])) {
            $html = (string) (new GLPIKey())->decrypt($html);
        }

        $ids = [];
        if (preg_match_all('/document\.send\.php\?docid(?:=|&#61;)(\d+)/', $html, $matches) > 0) {
            $ids = array_map('intval', $matches[1]);
        }

        $attach = (int) ($fields['attach_documents'] ?? NotificationSetting::ATTACH_NO_DOCUMENT);
        $attachAny = $attach !== NotificationSetting::ATTACH_NO_DOCUMENT;

        if ($attachAny || $html !== '') {
            foreach (self::linkedDocuments($fields, $attach) as $row) {
                $tag = (string) $row['tag'];
                if ($attachAny || ($tag !== '' && str_contains($html, $tag))) {
                    $ids[] = (int) $row['id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private static function linkedDocuments(array $fields, int $attach): iterable
    {
        global $DB;

        $triggerOnly = $attach === NotificationSetting::ATTACH_FROM_TRIGGER_ONLY;
        $itemtype = (string) ($fields[$triggerOnly ? 'itemtype_trigger' : 'itemtype'] ?? '');
        $itemsId = (int) ($fields[$triggerOnly ? 'items_id_trigger' : 'items_id'] ?? 0);

        if (!is_a($itemtype, CommonDBTM::class, true)) {
            return [];
        }

        $item = getItemForItemtype($itemtype);
        if ($item === false || !$item->getFromDB($itemsId)) {
            return [];
        }

        $criteria = ['itemtype' => $itemtype, 'items_id' => $itemsId];
        if (!$triggerOnly && $item instanceof CommonITILObject) {
            $criteria = $item->getAssociatedDocumentsCriteria(true);
        }

        $documentIds = [];
        foreach ($DB->request(['SELECT' => ['documents_id'], 'FROM' => Document_Item::getTable(), 'WHERE' => $criteria]) as $row) {
            $documentIds[] = (int) $row['documents_id'];
        }
        if ($documentIds === []) {
            return [];
        }

        return $DB->request([
            'SELECT' => ['id', 'tag'],
            'FROM' => Document::getTable(),
            'WHERE' => ['id' => $documentIds],
        ]);
    }
}
