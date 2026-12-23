<?php

namespace GlpiPlugin\Gdrivestorage;

use GlpiPlugin\Gdrivestorage\Auth\AuthenticatorFactory;
use GlpiPlugin\Gdrivestorage\Auth\AuthenticatorInterface;
use Google\Client;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception as GoogleServiceException;
use RuntimeException;
use Throwable;

final class DriveClient
{
    private const READ_CHUNK = 65536;
    private const FILES_ENDPOINT = 'https://www.googleapis.com/drive/v3/files/';
    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private Client $client;
    private Drive $service;
    private int $chunkSize;
    private string $rootFolderId;
    private string $lastError = '';

    public function __construct(
        AuthenticatorInterface $authenticator,
        string $rootFolderId,
        int $chunkSize = 8388608
    ) {
        $this->rootFolderId = trim($rootFolderId);
        $this->chunkSize = max(262144, $chunkSize);
        $this->client = new Client();
        $this->client->setApplicationName('GLPI GDrive Storage');
        $authenticator->configureClient($this->client);
        $this->client->setDefer(false);
        $this->service = new Drive($this->client);
    }

    /**
     * Cliente listo para operar con la carpeta configurada.
     */
    public static function fromSettings(): self
    {
        if (!Settings::isProvisioned()) {
            throw new RuntimeException('El plugin no está configurado: faltan credenciales o carpeta.');
        }

        $folderId = (string) (Settings::raw()['root_folder_id'] ?? '');
        if ($folderId === '') {
            throw new RuntimeException('El plugin no tiene una carpeta de almacenamiento configurada.');
        }

        return new self(
            AuthenticatorFactory::fromSettings(),
            $folderId,
            Settings::chunkBytes()
        );
    }

    /**
     * Cliente para verificar una carpeta candidata antes de guardarla en configuración.
     */
    public static function withFolder(string $folderId): self
    {
        return new self(
            AuthenticatorFactory::fromSettings(),
            $folderId,
            Settings::chunkBytes()
        );
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function getRootFolderId(): string
    {
        return $this->rootFolderId;
    }

    public function testAuthentication(): bool
    {
        try {
            $this->client->fetchAccessTokenWithAssertion();
            $token = $this->client->getAccessToken();
            if (!is_array($token) || empty($token['access_token'])) {
                $this->lastError = 'Google no devolvió un token de acceso.';
                return false;
            }

            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Verifica acceso de lectura/escritura a la carpeta y realiza una subida y borrado de prueba.
     */
    public function testConnection(): bool
    {
        $testPath = null;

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
                $this->lastError = 'La cuenta no tiene permiso de escritura en la carpeta seleccionada.';
                return false;
            }

            $testPath = tempnam(sys_get_temp_dir(), 'gdrs_');
            if ($testPath === false) {
                throw new RuntimeException('No se pudo crear el archivo temporal de prueba.');
            }
            $payload = 'GLPI GDrive Storage test ' . date('c') . "\n";
            file_put_contents($testPath, $payload);

            $testName = 'glpi-gdrive-test-' . bin2hex(random_bytes(6)) . '.txt';
            $driveId = $this->uploadFile($testPath, $testName, 'text/plain', $this->rootFolderId);
            $this->deleteFile($driveId);

            return true;
        } catch (Throwable $e) {
            $this->lastError = $this->normalizeError($e);
            return false;
        } finally {
            if ($testPath !== null && is_file($testPath)) {
                @unlink($testPath);
            }
        }
    }

    /**
     * Comprueba que la carpeta exista, sea carpeta y permita agregar hijos.
     */
    public function verifyFolder(string $folderId): bool
    {
        try {
            $folder = $this->service->files->get($folderId, [
                'fields' => 'id,name,mimeType,capabilities(canAddChildren)',
                'supportsAllDrives' => true,
            ]);

            if ($folder->getMimeType() !== self::FOLDER_MIME) {
                $this->lastError = 'El ID seleccionado no corresponde a una carpeta.';
                return false;
            }

            $capabilities = $folder->getCapabilities();
            if ($capabilities === null || !$capabilities->getCanAddChildren()) {
                $this->lastError = 'La cuenta no puede agregar archivos en esa carpeta.';
                return false;
            }

            return true;
        } catch (Throwable $e) {
            $this->lastError = $this->normalizeError($e);
            return false;
        }
    }

    public function ensureYearFolder(string $year): string
    {
        if (!preg_match('/^\d{4}$/', $year)) {
            throw new RuntimeException('Año de carpeta no válido.');
        }

        $rootId = str_replace(['\\', "'"], ['\\\\', "\\'"], $this->rootFolderId);
        $query = sprintf(
            "name = '%s' and mimeType = '%s' and '%s' in parents and trashed = false",
            $year,
            self::FOLDER_MIME,
            $rootId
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
            return (string) $files[0]->getId();
        }

        $folder = $this->service->files->create(
            new DriveFile([
                'name' => $year,
                'mimeType' => self::FOLDER_MIME,
                'parents' => [$this->rootFolderId],
            ]),
            ['fields' => 'id', 'supportsAllDrives' => true]
        );

        if ($folder->getId() === null) {
            throw new RuntimeException('Google Drive no devolvió el ID de la carpeta del año.');
        }

        return (string) $folder->getId();
    }

    public function uploadFile(
        string $localPath,
        string $fileName,
        string $mimeType,
        ?string $folderId = null
    ): string {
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

            $media = new MediaFileUpload(
                $this->client,
                $request,
                $mimeType,
                null,
                true,
                $this->chunkSize
            );
            $media->setFileSize($size);

            do {
                $chunk = fread($handle, $this->chunkSize);
                if ($chunk === false) {
                    throw new RuntimeException('Error leyendo el archivo local durante la subida.');
                }
                $status = $media->nextChunk($chunk);
            } while (!$status && !feof($handle));
        } finally {
            fclose($handle);
            $this->client->setDefer(false);
        }

        if (!$status instanceof DriveFile || $status->getId() === null) {
            throw new RuntimeException('Google Drive no devolvió el ID del archivo subido.');
        }

        return (string) $status->getId();
    }

    /**
     * Descarga a un temporal y solo reemplaza el destino si el contenido es el esperado.
     */
    public function downloadToFile(
        string $driveFileId,
        string $targetPath,
        string $expectedSha1 = '',
        string $expectedMd5 = ''
    ): void {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo crear el directorio: ' . $dir);
        }

        $response = $this->client->authorize()->get(
            self::FILES_ENDPOINT . rawurlencode($driveFileId) . '?alt=media&supportsAllDrives=true',
            ['stream' => true]
        );
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $detail = json_decode($response->getBody()->read(self::READ_CHUNK), true)['error']['message'] ?? '';
            throw new RuntimeException(
                "Google Drive respondió con el código $status" . (is_string($detail) && $detail !== '' ? ": $detail" : '.')
            );
        }

        $partial = $targetPath . '.' . bin2hex(random_bytes(4)) . '.part';
        $out = fopen($partial, 'wb');
        if ($out === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal: ' . $partial);
        }

        // GLPI guarda el SHA-1; los documentos muy antiguos pueden no tenerlo.
        $algorithm = $expectedSha1 !== '' ? 'sha1' : 'md5';
        $expected = strtolower($expectedSha1 !== '' ? $expectedSha1 : $expectedMd5);
        $context = hash_init($algorithm);
        $body = $response->getBody();

        try {
            while (!$body->eof()) {
                $chunk = $body->read(self::READ_CHUNK);
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('No se pudo escribir el archivo temporal: ' . $partial);
                }
                hash_update($context, $chunk);
            }
        } catch (Throwable $e) {
            fclose($out);
            @unlink($partial);
            throw $e;
        }

        fclose($out);

        $length = $response->getHeaderLine('Content-Length');
        if (ctype_digit($length) && filesize($partial) < (int) $length) {
            @unlink($partial);
            throw new RuntimeException('La descarga desde Google Drive se interrumpió.');
        }

        if ($expected !== '' && !hash_equals($expected, hash_final($context))) {
            @unlink($partial);
            throw new IntegrityException('El archivo de Google Drive no coincide con el documento de GLPI.');
        }

        if (!rename($partial, $targetPath)) {
            @unlink($partial);
            throw new RuntimeException('No se pudo guardar el archivo: ' . $targetPath);
        }
    }

    /**
     * @return bool false si Drive no encuentra el archivo: no existe o la cuenta no puede verlo
     */
    public function deleteFile(string $driveFileId): bool
    {
        try {
            $this->service->files->delete($driveFileId, ['supportsAllDrives' => true]);
        } catch (GoogleServiceException $e) {
            if ((int) $e->getCode() !== 404) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * Tamaño y MD5 del archivo según Drive, o null si no existe, no es visible o está en la papelera.
     *
     * @return array{size: ?int, md5: string}|null
     */
    public function fileState(string $driveFileId): ?array
    {
        try {
            $file = $this->service->files->get($driveFileId, [
                'fields' => 'size,md5Checksum,trashed',
                'supportsAllDrives' => true,
            ]);
        } catch (GoogleServiceException $e) {
            if ((int) $e->getCode() !== 404) {
                throw $e;
            }

            return null;
        }

        if ($file->getTrashed()) {
            return null;
        }

        return [
            'size' => $file->getSize() !== null ? (int) $file->getSize() : null,
            'md5' => strtolower((string) $file->getMd5Checksum()),
        ];
    }

    /**
     * Igual que GLPI: conserva solo `tipo/subtipo`. Un valor mal formado, como
     * `image/png,text/html`, haría que el navegador abriera el archivo como página web.
     */
    public static function normalizeMime(string $mime): string
    {
        $mime = preg_replace('/[\x00-\x1F\x7F]/', '', $mime) ?? '';
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));

        return preg_match('#^[a-z0-9_.+-]+/[a-z0-9_.+-]+$#D', $mime) === 1 ? $mime : 'application/octet-stream';
    }

    public static function sendHeaders(string $mimeType, string $fileName, ?int $size): void
    {
        // Como GLPI: un SVG puede contener scripts, así que siempre se descarga.
        $mimeType = self::normalizeMime($mimeType);
        $inline = $mimeType === 'application/pdf'
            || (str_starts_with($mimeType, 'image/') && !str_starts_with($mimeType, 'image/svg'));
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

    private function normalizeError(Throwable $e): string
    {
        if ($e instanceof GoogleServiceException) {
            $message = trim($e->getMessage());
            if (stripos($message, 'invalid_grant') !== false) {
                return 'La autorización de Google fue revocada o expiró. Vuelva a conectar la cuenta.';
            }
            if (stripos($message, 'storageQuotaExceeded') !== false) {
                return 'La cuota de almacenamiento de Google Drive está agotada.';
            }
            if (stripos($message, 'insufficientPermissions') !== false || str_contains($message, '403')) {
                return 'La cuenta no tiene permisos suficientes sobre la carpeta seleccionada.';
            }
            if (stripos($message, 'notFound') !== false || str_contains($message, '404')) {
                return 'La carpeta configurada no existe o la aplicación no tiene acceso a ella.';
            }

            return $message !== '' ? $message : 'Error de Google Drive (' . $e->getCode() . ').';
        }

        return $e->getMessage();
    }
}
