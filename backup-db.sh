#!/usr/bin/env bash
# Backup database Layanan Inventori ATK ke folder backup/ (di luar Git). Aman dijalankan kapan saja.
# MySQL/MariaDB: mysqldump dari container mysql. SQLite: salin berkas database.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")" && pwd)"
INV="$ROOT/inventori-atk"
OUT="$ROOT/backup"
TS="$(date +%Y%m%d-%H%M%S)"
mkdir -p "$OUT"

[ -f "$INV/.env" ] || { echo "Berkas $INV/.env tidak ditemukan."; exit 1; }
DBC="$(grep -E '^DB_CONNECTION=' "$INV/.env" | tail -1 | cut -d= -f2- | tr -d '"' | tr -d "'")"

case "$DBC" in
  mysql|mariadb)
    BERKAS="$OUT/db-$TS.sql.gz"
    ( cd "$INV" && docker compose exec -T mysql sh -c 'mysqldump --no-tablespaces --single-transaction -uroot ${MYSQL_ROOT_PASSWORD:+-p"$MYSQL_ROOT_PASSWORD"} "$MYSQL_DATABASE"' ) | gzip > "$BERKAS"
    ;;
  sqlite)
    BERKAS="$OUT/db-$TS.sqlite"
    cp "$INV/database/database.sqlite" "$BERKAS"
    ;;
  *)
    echo "DB_CONNECTION '$DBC' tidak dikenali. Backup dibatalkan."; exit 1 ;;
esac

UKURAN=$(wc -c < "$BERKAS")
if [ "$UKURAN" -lt 200 ]; then
  echo "Backup tampak kosong ($UKURAN byte). Pastikan container mysql menyala (sail up -d)."; rm -f "$BERKAS"; exit 1
fi
echo "Backup tersimpan: $BERKAS ($UKURAN byte)"
