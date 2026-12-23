<?php

namespace GlpiPlugin\Gdrivestorage;

use GLPIKey;

final class Requirements
{
    /**
     * @return array<int, array{id: string, label: string, ok: bool, detail: string}>
     */
    public static function checkAll(): array
    {
        $items = [];

        $minGlpi = defined('PLUGIN_GDRIVESTORAGE_MIN_GLPI') ? PLUGIN_GDRIVESTORAGE_MIN_GLPI : '12.0.0';
        $maxGlpi = defined('PLUGIN_GDRIVESTORAGE_MAX_GLPI') ? PLUGIN_GDRIVESTORAGE_MAX_GLPI : '12.0.99';
        $glpiOk = version_compare(GLPI_VERSION, $minGlpi, '>=')
            && version_compare(GLPI_VERSION, $maxGlpi, '<=');
        $items[] = [
            'id' => 'glpi',
            'label' => sprintf('GLPI entre %s y %s', $minGlpi, $maxGlpi),
            'ok' => $glpiOk,
            'detail' => 'Versión detectada: ' . GLPI_VERSION,
        ];

        $phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
        $items[] = [
            'id' => 'php',
            'label' => 'PHP 8.1 o superior',
            'ok' => $phpOk,
            'detail' => 'Versión detectada: ' . PHP_VERSION,
        ];

        $vendorOk = file_exists(dirname(__DIR__) . '/vendor/autoload.php');
        $googleOk = $vendorOk && class_exists(\Google\Client::class);
        $items[] = [
            'id' => 'vendor',
            'label' => 'Dependencias de Composer (google/apiclient)',
            'ok' => $googleOk,
            'detail' => $googleOk
                ? 'vendor/autoload.php y Google\\Client disponibles.'
                : 'Ejecute "composer install" o utilice el paquete ZIP con vendor/ incluido.',
        ];

        $missingExt = [];
        foreach (['curl', 'openssl', 'json', 'mbstring', 'fileinfo'] as $ext) {
            if (!extension_loaded($ext)) {
                $missingExt[] = $ext;
            }
        }
        $items[] = [
            'id' => 'extensions',
            'label' => 'Extensiones PHP: curl, openssl, json, mbstring, fileinfo',
            'ok' => $missingExt === [],
            'detail' => $missingExt === []
                ? 'Todas las extensiones requeridas están cargadas.'
                : 'Faltan: ' . implode(', ', $missingExt),
        ];

        $httpsOk = Settings::hasHttps();
        $items[] = [
            'id' => 'https',
            'label' => 'URL base de GLPI con HTTPS',
            'ok' => $httpsOk,
            'detail' => $httpsOk
                ? 'URL base: ' . Settings::urlBase()
                : 'Configure "URL de la aplicación" en Configuración general de GLPI con https:// (actual: '
                    . (Settings::urlBase() !== '' ? Settings::urlBase() : 'vacía') . ').',
        ];

        $keyOk = class_exists(GLPIKey::class);
        $items[] = [
            'id' => 'glpikey',
            'label' => 'GLPIKey disponible para cifrar credenciales',
            'ok' => $keyOk,
            'detail' => $keyOk ? 'Los secretos se almacenarán cifrados.' : 'GLPIKey no está disponible en esta versión.',
        ];

        $docDir = defined('GLPI_DOC_DIR') ? GLPI_DOC_DIR : '';
        $docOk = $docDir !== '' && is_dir($docDir) && is_writable($docDir);
        $items[] = [
            'id' => 'docdir',
            'label' => 'Directorio de documentos de GLPI escribible',
            'ok' => $docOk,
            'detail' => $docOk ? 'Directorio: ' . $docDir : 'No se puede escribir en ' . $docDir,
        ];

        return $items;
    }

    public static function allOk(): bool
    {
        foreach (self::checkAll() as $item) {
            if (!$item['ok']) {
                return false;
            }
        }

        return true;
    }
}
