<#
.SYNOPSIS
    Construye el ZIP distribuible del plugin GDrive Storage incluyendo vendor/.

.DESCRIPTION
    Genera dist/gdrivestorage-<version>.zip con una carpeta raíz gdrivestorage/
    lista para descomprimir en plugins/ de GLPI. Requiere que vendor/ exista
    (composer install --no-dev --optimize-autoloader).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\build-zip.ps1
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$root = Split-Path -Parent $PSScriptRoot
$pluginName = 'gdrivestorage'

$setup = Get-Content -Raw -LiteralPath (Join-Path $root 'setup.php')
if ($setup -notmatch "PLUGIN_GDRIVESTORAGE_VERSION',\s*'([^']+)'") {
    throw 'No se pudo detectar PLUGIN_GDRIVESTORAGE_VERSION en setup.php'
}
$version = $Matches[1]

if (-not (Test-Path -LiteralPath (Join-Path $root 'vendor\autoload.php'))) {
    throw "Falta vendor\autoload.php. Ejecute 'composer install --no-dev --optimize-autoloader' antes de construir el ZIP."
}

$distDir = Join-Path $root 'dist'
if (-not (Test-Path -LiteralPath $distDir)) {
    New-Item -ItemType Directory -Path $distDir | Out-Null
}
$output = Join-Path $distDir "$pluginName-$version.zip"
if (Test-Path -LiteralPath $output) {
    Remove-Item -LiteralPath $output -Force
}

$staging = Join-Path ([System.IO.Path]::GetTempPath()) ("gdrs-build-" + [Guid]::NewGuid().ToString('N'))
$pluginDir = Join-Path $staging $pluginName
New-Item -ItemType Directory -Path $pluginDir -Force | Out-Null

$excludeTop = @('.git', 'dist', 'scripts', 'tests', 'node_modules', '.gitignore')
$excludeExt = @('.zip', '.part', '.log')

function Copy-PluginTree {
    param([string]$Source, [string]$Target, [bool]$IsTop = $false)

    if (-not (Test-Path -LiteralPath $Target)) {
        New-Item -ItemType Directory -Path $Target -Force | Out-Null
    }

    Get-ChildItem -LiteralPath $Source -Force | ForEach-Object {
        if ($IsTop -and ($excludeTop -contains $_.Name)) {
            return
        }
        if ($_.PSIsContainer) {
            Copy-PluginTree -Source $_.FullName -Target (Join-Path $Target $_.Name)
        } else {
            if ($_.Name -eq '.DS_Store') {
                return
            }
            if ($excludeExt -contains $_.Extension.ToLowerInvariant()) {
                return
            }
            Copy-Item -LiteralPath $_.FullName -Destination (Join-Path $Target $_.Name) -Force
        }
    }
}

try {
    Copy-PluginTree -Source $root -Target $pluginDir -IsTop $true
    [System.IO.Compression.ZipFile]::CreateFromDirectory($staging, $output)
    Write-Output "ZIP generado: $output"
} finally {
    if (Test-Path -LiteralPath $staging) {
        Remove-Item -LiteralPath $staging -Recurse -Force
    }
}
