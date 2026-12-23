#!/usr/bin/env bash
#
# Construye el ZIP distribuible del plugin incluyendo vendor/.
# Uso: bash scripts/build-zip.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLUGIN_NAME="gdrivestorage"
VERSION="$(sed -n "s/.*PLUGIN_GDRIVESTORAGE_VERSION', '\([^']*\)'.*/\1/p" "$ROOT/setup.php" | head -n 1)"

if [[ -z "$VERSION" ]]; then
    echo "No se pudo detectar PLUGIN_GDRIVESTORAGE_VERSION en setup.php" >&2
    exit 1
fi

if [[ ! -f "$ROOT/vendor/autoload.php" ]]; then
    echo "Falta vendor/autoload.php. Ejecute 'composer install --no-dev --optimize-autoloader' antes de construir el ZIP." >&2
    exit 1
fi

mkdir -p "$ROOT/dist"
OUTPUT="$ROOT/dist/${PLUGIN_NAME}-${VERSION}.zip"
rm -f "$OUTPUT"

STAGING="$(mktemp -d)"
trap 'rm -rf "$STAGING"' EXIT
mkdir -p "$STAGING/$PLUGIN_NAME"

cp -a "$ROOT/." "$STAGING/$PLUGIN_NAME/"
rm -rf \
    "$STAGING/$PLUGIN_NAME/.git" \
    "$STAGING/$PLUGIN_NAME/.gitignore" \
    "$STAGING/$PLUGIN_NAME/dist" \
    "$STAGING/$PLUGIN_NAME/scripts" \
    "$STAGING/$PLUGIN_NAME/tests" \
    "$STAGING/$PLUGIN_NAME/node_modules"
find "$STAGING/$PLUGIN_NAME" -type f \( -name '*.zip' -o -name '*.part' -o -name '*.log' -o -name '.DS_Store' \) -delete

if command -v zip >/dev/null 2>&1; then
    (cd "$STAGING" && zip -r -q -9 "$OUTPUT" "$PLUGIN_NAME")
elif command -v php >/dev/null 2>&1; then
    php "$ROOT/scripts/build-zip.php"
    exit $?
else
    echo "No se encontró 'zip' ni 'php'. Instale zip o ejecute scripts/build-zip.php dentro del contenedor de GLPI." >&2
    exit 1
fi

echo "ZIP generado: $OUTPUT"
