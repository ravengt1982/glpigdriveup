<?php

/**
 * Construye el ZIP distribuible del plugin incluyendo vendor/.
 * Uso: php scripts/build-zip.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "La extensión zip de PHP no está disponible.\n");
    exit(1);
}

$root = dirname(__DIR__);
$setup = (string) file_get_contents($root . '/setup.php');
$version = '';
if (preg_match("/PLUGIN_GDRIVESTORAGE_VERSION',\\s*'([^']+)'/", $setup, $matches) === 1) {
    $version = $matches[1];
}
if ($version === '') {
    fwrite(STDERR, "No se pudo detectar PLUGIN_GDRIVESTORAGE_VERSION en setup.php\n");
    exit(1);
}
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Falta vendor/autoload.php. Ejecute composer install --no-dev --optimize-autoloader.\n");
    exit(1);
}

$pluginName = 'gdrivestorage';
$distDir = $root . '/dist';
if (!is_dir($distDir) && !mkdir($distDir, 0755, true) && !is_dir($distDir)) {
    fwrite(STDERR, "No se pudo crear el directorio dist/\n");
    exit(1);
}
$output = $distDir . '/' . $pluginName . '-' . $version . '.zip';
if (is_file($output)) {
    unlink($output);
}

$excludeDirs = ['.git', 'dist', 'scripts', 'tests', 'node_modules'];
$excludeFiles = ['.gitignore', '.DS_Store'];

$zip = new ZipArchive();
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "No se pudo crear el ZIP: $output\n");
    exit(1);
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $current) use ($root, $excludeDirs): bool {
            $relative = str_replace('\\', '/', substr($current->getPathname(), strlen($root) + 1));
            $top = explode('/', $relative)[0];

            return !in_array($top, $excludeDirs, true);
        }
    )
);

$added = 0;
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile()) {
        continue;
    }
    $name = $file->getFilename();
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if (
        in_array($name, $excludeFiles, true)
        || str_ends_with($name, '.zip')
        || str_ends_with($name, '.part')
        || str_ends_with($name, '.log')
    ) {
        continue;
    }
    $zip->addFile($file->getPathname(), $pluginName . '/' . $relative);
    $added++;
}

$zip->close();

if ($added === 0) {
    fwrite(STDERR, "No se añadió ningún archivo al ZIP.\n");
    exit(1);
}

echo "ZIP generado: $output ($added archivos)\n";
