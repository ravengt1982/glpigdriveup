<?php

namespace GlpiPlugin\Gdrivestorage;

use Google\Client;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception as GoogleServiceException;
use RuntimeException;
use Throwable;

final class DriveClient
{
    private const CHUNK_SIZE = 8388608;
    private const READ_CHUNK = 65536;
    private const FILES_ENDPOINT = 'https://www.googleapis.com/drive/v3/files/';
    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private Client $client;
    private Drive $service;
    private string $rootFolderId;
    private string $lastError = '';

    public function __construct(string $serviceAccountJson, string $rootFolderId)
    {
        $credentials = json_decode($serviceAccountJson, true);

        if (!is_array($credentials)) {
            throw new RuntimeException('Las credenciales de la cuenta de servicio no son válidas.');
        }

        $this->rootFolderId = $rootFolderId;
        $this->client = new Client();
        $this->client->setApplicationName('GLPI GDrive Storage');
        $this->client->setAuthConfig($credentials);
        $this->client->setScopes([Drive::DRIVE]);
        $this->client->setDefer(false);
        $this->service = new Drive($this->client);
    }

    public static function fromSettings(): self
    {
        $json = Settings::serviceAccountJson();
        $settings = Settings::all();

        if ($json === null || $settings['root_folder_id'] === '') {
            throw new RuntimeException('El plugin no está configurado.');
        }

        return new self($json, $settings['root_folder_id']);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function testConnection(): bool
    {
        try {
            $folder = $this->service->files->get($this->rootFolderId, [
                'fields' => 'id,name,mimeType,capabilities(canAddChildren)',
                'supportsAllDrives' => true,
            ]);

            if ($folder->getMimeType() !== self::FOLDER_MIME) {
                $this->lastError = 'El ID configurado no corresponde a una carpeta o Unidad compartida.';
                return false;
            }

            $capabilities = $folder->getCapabilities();
            if ($capabilities === null || !$capabilities->getCanAddChildren()) {
                $this->lastError = 'La cuenta de servicio no tiene permiso de escritura en la Unidad compartida.';
                return false;
            }

            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    public function ensureYearFolder(string $year): string
    {
        if (!preg_match('/^\d{4}$/', $year)) {
            throw new RuntimeException('Año de carpeta no válido.');
        }

        $query = sprintf(
            "name = '%s' and mimeType = '%s' and '%s' in parents and trashed = false",
            $year,
            self::FOLDER_MIME,
            $this->rootFolderId
        );

        $list = $this->service->files->listFiles([
            'q' => $query,
            'fields' => 'files(id,name)',
            'pageSize' => 1,
            'supportsAllDrives' => true,
            'includeItemsFromAllDrives' => true,
            'corpora' => 'allDrives',
        ]);

        $files = $list->getFiles();
        if (!empty($files)) {
            return $files[0]->getId();
        }

        $folder = $this->service->files->create(
            new DriveFile([
                'name' => $year,
                'mimeType' => self::FOLDER_MIME,
                'parents' => [$this->rootFolderId],
            ]),
            ['fields' => 'id', 'supportsAllDrives' => true]
        );

        return $folder->getId();
    }

    public function uploadFile(string $localPath, string $fileName, string $mimeType, ?string $folderId = null): string
    {
        if (!is_file($localPath) || !is_readable($localPath)) {
            throw new RuntimeException('No se puede leer el archivo local: ' . $localPath);
        }

        $parent = $folderId ?? $this->ensureYearFolder((string) date('Y'));
        $metadata = new DriveFile(['name' => $fileName, 'parents' => [$parent]]);
        $size = (int) filesize($localPath);

        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el archivo local.');
        }

        $status = false;
        $this->client->setDefer(true);

        try {
            $request = $this->service->files->create($metadata, [
                'fields' => 'id',
                'supportsAllDrives' => true,
            ]);

            $media = new MediaFileUpload($this->client, $request, $mimeType, null, true, self::CHUNK_SIZE);
            $media->setFileSize($size);

            do {
                $chunk = fread($handle, self::CHUNK_SIZE);
                $status = $media->nextChunk($chunk);
            } while (!$status && !feof($handle));
        } finally {
            fclose($handle);
            $this->client->setDefer(false);
        }

        if (!$status instanceof DriveFile || $status->getId() === null) {
            throw new RuntimeException('Google Drive no devolvió el ID del archivo subido.');
        }

        return $status->getId();
    }

    public function streamFile(string $driveFileId, string $fileName, string $mimeType, ?string $cachePath = null): void
    {
        $meta = $this->service->files->get($driveFileId, [
            'fields' => 'size',
            'supportsAllDrives' => true,
        ]);
        $size = $meta->getSize() !== null ? (int) $meta->getSize() : null;

        $response = $this->client->authorize()->get(
            self::FILES_ENDPOINT . rawurlencode($driveFileId) . '?alt=media&supportsAllDrives=true',
            ['stream' => true]
        );

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        self::sendHeaders($mimeType, $fileName, $size);

        $body = $response->getBody();
        $partial = null;
        $out = false;

        if ($cachePath !== null) {
            $dir = dirname($cachePath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $partial = $cachePath . '.part';
            $out = @fopen($partial, 'wb');
        }

        try {
            while (!$body->eof() && !connection_aborted()) {
                $chunk = $body->read(self::READ_CHUNK);
                echo $chunk;
                if ($out !== false) {
                    fwrite($out, $chunk);
                }
                flush();
            }
            $completed = $body->eof() && !connection_aborted();
        } finally {
            if ($out !== false) {
                fclose($out);
            }
            if ($partial !== null) {
                if (isset($completed) && $completed) {
                    rename($partial, $cachePath);
                } else {
                    @unlink($partial);
                }
            }
        }
    }

    public function downloadToFile(string $driveFileId, string $targetPath): string
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo crear el directorio: ' . $dir);
        }

        $response = $this->client->authorize()->get(
            self::FILES_ENDPOINT . rawurlencode($driveFileId) . '?alt=media&supportsAllDrives=true',
            ['stream' => true]
        );

        $partial = $targetPath . '.part';
        $out = fopen($partial, 'wb');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal: ' . $partial);
        }

        $context = hash_init('md5');
        $body = $response->getBody();

        try {
            while (!$body->eof()) {
                $chunk = $body->read(self::READ_CHUNK);
                fwrite($out, $chunk);
                hash_update($context, $chunk);
            }
        } catch (Throwable $e) {
            fclose($out);
            @unlink($partial);
            throw $e;
        }

        fclose($out);
        rename($partial, $targetPath);

        return hash_final($context);
    }

    public function deleteFile(string $driveFileId): void
    {
        try {
            $this->service->files->delete($driveFileId, ['supportsAllDrives' => true]);
        } catch (GoogleServiceException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public static function sendHeaders(string $mimeType, string $fileName, ?int $size): void
    {
        $inline = str_starts_with($mimeType, 'image/') || $mimeType === 'application/pdf';
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $fileName) ?? 'archivo';

        header('Content-Type: ' . $mimeType);
        header(sprintf(
            "Content-Disposition: %s; filename=\"%s\"; filename*=UTF-8''%s",
            $inline ? 'inline' : 'attachment',
            $ascii,
            rawurlencode($fileName)
        ));
        if ($size !== null) {
            header('Content-Length: ' . $size);
        }
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0, must-revalidate');
    }
}
