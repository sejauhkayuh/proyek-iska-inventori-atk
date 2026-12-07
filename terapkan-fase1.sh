#!/usr/bin/env bash
# Menerapkan Fase 1 dengan aman: backup -> test (database sementara) -> migrasi aditif -> data master awal.
# Database dan data lama tidak dihapus. Jalankan dari folder root repositori: bash terapkan-fase1.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")" && pwd)"
INV="$ROOT/inventori-atk"
NOT="$ROOT/layanan-notifikasi"

gabung_env() { # $1 = berkas env, $2 = berkas tambahan
  [ -f "$1" ] || return 0
  while IFS= read -r baris; do
    [ -z "$baris" ] && continue
    kunci="${baris%%=*}"
    if grep -q "^${kunci}=" "$1"; then sed -i "s|^${kunci}=.*|${baris}|" "$1"; else echo "$baris" >> "$1"; fi
  done < "$2"
}

echo "=== 1. Pemeriksaan awal ==="
[ -f "$INV/.env" ] || { echo "Berkas inventori-atk/.env tidak ditemukan."; exit 1; }
( cd "$INV" && ./vendor/bin/sail ps >/dev/null 2>&1 ) || { echo "Layanan belum menyala. Jalankan dulu: cd inventori-atk && ./vendor/bin/sail up -d"; exit 1; }

echo "=== 2. Backup database ==="
bash "$ROOT/backup-db.sh"

echo "=== 3. Pengaturan .env ==="
gabung_env "$INV/.env" "$ROOT/env-tambahan-fase1.txt"
gabung_env "$INV/.env.example" "$ROOT/env-tambahan-fase1.txt"
grep -q '^backup/' "$ROOT/.gitignore" 2>/dev/null || echo 'backup/' >> "$ROOT/.gitignore"

echo "=== 4. Test (memakai SQLite di memori; database asli TIDAK disentuh) ==="
( cd "$INV" && ./vendor/bin/sail artisan config:clear >/dev/null && ./vendor/bin/sail artisan test ) || {
  echo; echo "Test GAGAL. Database asli belum diubah. Perbaiki dulu (kirim pesan galatnya), lalu ulangi."; exit 1; }
if ( cd "$NOT" && ./vendor/bin/sail ps >/dev/null 2>&1 ); then
  ( cd "$NOT" && ./vendor/bin/sail artisan test ) || { echo "Test layanan-notifikasi GAGAL. Database asli belum diubah."; exit 1; }
else
  echo "(layanan-notifikasi tidak menyala; test-nya dilewati. Jalankan sail up -d di sana lalu sail artisan test.)"
fi

echo "=== 5. Migrasi database (aditif, data lama dipertahankan) ==="
( cd "$INV" && ./vendor/bin/sail artisan migrate --force && ./vendor/bin/sail artisan atk:master-awal )

echo "=== 6. Keycloak: peran baru ==="
echo "Realm Keycloak berisi enam peran baru dan akun demo untuk tiap peran. Karena realm hanya diimpor saat Keycloak dibuat,"
echo "container Keycloak perlu dibuat ulang. Akun yang dibuat manual lewat Admin Console (di luar realm-atk.json) akan hilang."
read -rp "Buat ulang container Keycloak sekarang? (y/N) " jawab
if [ "${jawab:-N}" = "y" ] || [ "${jawab:-N}" = "Y" ]; then
  ( cd "$INV" && ./vendor/bin/sail stop keycloak && ./vendor/bin/sail rm -f keycloak && ./vendor/bin/sail up -d keycloak )
  echo "Keycloak dibuat ulang; tunggu sekitar 1 menit sampai http://localhost:8080 siap."
else
  echo "Dilewati. Jalankan manual nanti: cd inventori-atk && ./vendor/bin/sail stop keycloak && ./vendor/bin/sail rm -f keycloak && ./vendor/bin/sail up -d keycloak"
fi

if ! grep -q "Fase 1" "$ROOT/README.md" 2>/dev/null; then
  cat >> "$ROOT/README.md" <<'MD'

## Fase 1: manajemen gudang

Enam peran, master data, siklus permintaan (diajukan, disetujui, diserahkan), dashboard, laporan persediaan, dan audit log.
Cara menerapkan, peran, dan alur kerja ada di [README-FASE1.md](README-FASE1.md); daftar hak akses di [docs/peran-dan-akses.md](docs/peran-dan-akses.md).
MD
fi

echo
echo "Selesai. Buka http://localhost:3000. Akun demo dan alur kerja: README-FASE1.md"
echo "Untuk membatalkan: bash restore-db.sh <berkas di folder backup/>"
