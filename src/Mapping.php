<?php

namespace GlpiPlugin\Gdrivestorage;

use RuntimeException;

final class Mapping
{
    public const TABLE = 'glpi_plugin_gdrivestorage_documents';

    public static function getByDocument(int $documentId): ?array
    {
        global $DB;

        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['documents_id' => $documentId], 'LIMIT' => 1]) as $row) {
            return $row;
        }

        return null;
    }

    public static function all(): array
    {
        global $DB;

        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    public static function expiredCache(string $now): array
    {
        global $DB;

        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['cache_expires_at' => ['<', $now]]]) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    public static function count(): int
    {
        return countElementsInTable(self::TABLE);
    }

    public static function insert(array $data): void
    {
        global $DB;

        if (!$DB->insert(self::TABLE, $data)) {
            throw new RuntimeException('No se pudo registrar el mapeo del documento.');
        }
    }

    public static function setCacheExpiry(int $documentId, ?string $expiresAt): void
    {
        global $DB;

        $DB->update(self::TABLE, ['cache_expires_at' => $expiresAt], ['documents_id' => $documentId]);
    }

    public static function deleteByDocument(int $documentId): void
    {
        global $DB;

        $DB->delete(self::TABLE, ['documents_id' => $documentId]);
    }
}
