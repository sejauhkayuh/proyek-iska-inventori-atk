#!/usr/bin/env bash
# Mengisi data awal untuk demo: satu barang (ATK-001) dengan stok 10. Memakai token service account atk-skrip.
cd "$(dirname "$0")" || exit 1
source ./lib-token.sh
BASE=${BASE:-http://localhost/api/v1}
TOKEN=$(ambil_token) || { echo "Gagal meminta token. Pastikan Keycloak berjalan di $KC"; exit 1; }
H=(-H 'Content-Type: application/json' -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN")

echo "== Tambah barang ATK-001 dengan stok awal 10 =="
curl -s "${H[@]}" -X POST "$BASE/barang" -d '{"kode":"ATK-001","nama":"Kertas A4 80 gram","satuan":"rim","stok_minimum":5,"stok":10}'
echo
