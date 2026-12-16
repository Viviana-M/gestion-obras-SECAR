#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────────────
# Copia de seguridad de la base de datos (SQLite) ANTES de desplegar.
# Respalda TODO lo que hay: distribuciones hechas y en borrador, provisiones,
# estados de obra, otros costos, responsables, etc. (toda la base).
#
# Uso (en el servidor, dentro de la carpeta del proyecto):
#     bash scripts/backup-db.sh
#
# Deja el respaldo en  storage/app/backups/  con la fecha y hora en el nombre.
# Es SOLO LECTURA sobre la base original: no la modifica.
# ──────────────────────────────────────────────────────────────────────────────
set -euo pipefail

# Raíz del proyecto (una carpeta arriba de este script), sin importar desde dónde se ejecute.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

# Ruta de la base: DB_DATABASE del .env si está, o la ruta por defecto de Laravel.
DB_FILE=""
if [ -f .env ]; then
    DB_FILE="$(grep -E '^DB_DATABASE=' .env | head -n1 | cut -d= -f2- | tr -d '"' | tr -d "'" | xargs || true)"
fi
[ -z "${DB_FILE}" ] && DB_FILE="database/database.sqlite"
# Si es ruta relativa, resolverla contra la raíz del proyecto.
case "$DB_FILE" in
    /*) : ;;                       # ya es absoluta
    *)  DB_FILE="$ROOT/$DB_FILE" ;;
esac

if [ ! -f "$DB_FILE" ]; then
    echo "✗ No encuentro la base de datos en: $DB_FILE" >&2
    echo "  Revisa DB_DATABASE en el .env." >&2
    exit 1
fi

STAMP="$(date +%Y%m%d_%H%M%S)"
DEST_DIR="$ROOT/storage/app/backups"
DEST="$DEST_DIR/database_${STAMP}.sqlite"
mkdir -p "$DEST_DIR"

# Preferir la copia "online" de SQLite (consistente aunque la app esté en uso y use WAL).
# Si no está el cliente sqlite3, copiar el archivo y sus acompañantes (-wal, -shm).
if command -v sqlite3 >/dev/null 2>&1; then
    sqlite3 "$DB_FILE" ".backup '$DEST'"
    METODO="sqlite3 .backup (consistente)"
else
    cp -p "$DB_FILE" "$DEST"
    [ -f "${DB_FILE}-wal" ] && cp -p "${DB_FILE}-wal" "${DEST}-wal" || true
    [ -f "${DB_FILE}-shm" ] && cp -p "${DB_FILE}-shm" "${DEST}-shm" || true
    METODO="copia de archivo (sqlite3 no disponible)"
fi

TAM="$(du -h "$DEST" | cut -f1)"
COMMIT="$(git rev-parse --short HEAD 2>/dev/null || echo 'desconocido')"

echo "✓ Respaldo creado:"
echo "    archivo : $DEST  ($TAM)"
echo "    método  : $METODO"
echo "    código  : commit $COMMIT  (para volver el código a este punto si hace falta)"
echo
echo "Para RESTAURAR esta copia más tarde (detén el sitio si puedes):"
echo "    cp '$DEST' '$DB_FILE'"
