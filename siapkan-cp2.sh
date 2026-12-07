#!/usr/bin/env bash
# Menyiapkan Checkpoint 2: .env, library JWT, Keycloak + UI (docker), migrasi, dan test.
# Jalankan dari folder root repositori di terminal Ubuntu (WSL): bash siapkan-cp2.sh
set -e
ROOT="$(cd "$(dirname "$0")" && pwd)"
INV="$ROOT/inventori-atk"

gabung_env() { # $1 = folder layanan, $2 = berkas env, $3 = berkas tambahan
  local f="$1/$2" t="$1/$3"
  [ -f "$f" ] || return 0
  while IFS= read -r baris; do
    [ -z "$baris" ] && continue
    local kunci="${baris%%=*}"
    if grep -q "^${kunci}=" "$f"; then sed -i "s|^${kunci}=.*|${baris}|" "$f"; else echo "$baris" >> "$f"; fi
  done < "$t"
}

[ -d "$INV" ] || { echo "Folder inventori-atk tidak ditemukan di $ROOT"; exit 1; }
[ -d "$ROOT/ui-atk" ] || { echo "Folder ui-atk tidak ditemukan. Ekstrak paket Checkpoint 2 dulu."; exit 1; }

echo "=== .env ==="
gabung_env "$INV" .env env-tambahan-cp2.txt
gabung_env "$INV" .env.example env-tambahan-cp2.txt

echo "=== menyalakan layanan (Keycloak dan UI diunduh pada percobaan pertama, bisa beberapa menit) ==="
( cd "$INV"
  ./vendor/bin/sail up -d
  ./vendor/bin/sail composer require firebase/php-jwt --no-interaction
  ./vendor/bin/sail artisan config:clear
  ./vendor/bin/sail artisan migrate --force
  ./vendor/bin/sail artisan test
)

if ! grep -q "Checkpoint 2" "$ROOT/README.md" 2>/dev/null; then
  cat >> "$ROOT/README.md" <<'MD'

## Checkpoint 2: autentikasi, peran, dan UI

Login lewat Keycloak (OAuth 2.0 + PKCE), otorisasi berbasis peran (karyawan dan petugas), UI web, dan buku transaksi.
Cara menjalankan, akun uji, peta akses, dan skenario demo ada di [README-CP2.md](README-CP2.md).
MD
fi

echo
echo "Selesai."
echo "  UI                 : http://localhost:3000"
echo "  Keycloak (admin)   : http://localhost:8080   (admin / admin)"
echo "  API Inventori      : http://localhost/api/v1/saya  (butuh token)"
echo "  RabbitMQ Management: http://localhost:15672  (atk / atk)"
echo "Keycloak butuh sekitar 30-60 detik untuk siap. Akun uji ada di README-CP2.md."
