#!/usr/bin/env bash
# Memulihkan database dari berkas backup (untuk membatalkan perubahan). Contoh:
#   bash restore-db.sh backup/db-20261201-101500.sql.gz
# PERINGATAN: seluruh isi database sekarang akan diganti dengan isi backup.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")" && pwd)"
INV="$ROOT/inventori-atk"
BERKAS="${1:-}"
[ -n "$BERKAS" ] && [ -f "$BERKAS" ] || { echo "Pemakaian: bash restore-db.sh <berkas backup>"; ls -1 "$ROOT/backup" 2>/dev/null || true; exit 1; }

read -rp "Database sekarang akan DIGANTI dengan isi $BERKAS. Ketik YA untuk lanjut: " jawab
[ "$jawab" = "YA" ] || { echo "Dibatalkan."; exit 1; }

DBC="$(grep -E '^DB_CONNECTION=' "$INV/.env" | tail -1 | cut -d= -f2- | tr -d '"' | tr -d "'")"
case "$DBC" in
  mysql|mariadb)
    gunzip -c "$BERKAS" | ( cd "$INV" && docker compose exec -T mysql sh -c 'mysql -uroot ${MYSQL_ROOT_PASSWORD:+-p"$MYSQL_ROOT_PASSWORD"} "$MYSQL_DATABASE"' )
    ;;
  sqlite)
    cp "$BERKAS" "$INV/database/database.sqlite"
    ;;
  *) echo "DB_CONNECTION '$DBC' tidak dikenali."; exit 1 ;;
esac
echo "Database dipulihkan dari $BERKAS."
