#!/usr/bin/env bash
# Demo API dengan autentikasi dan siklus permintaan baru:
# 401, ajukan (201), isi tidak valid (422), serah sebelum disetujui (409), setujui (200), serahkan (200), setujui lagi (409).
# Memakai token service account atk-skrip (client credentials; berperan karyawan, petugas gudang, kepala purchasing).
cd "$(dirname "$0")" || exit 1
source ./lib-token.sh
BASE=${BASE:-http://localhost/api/v1}
TOKEN=$(ambil_token) || { echo "Gagal meminta token. Pastikan Keycloak berjalan di $KC"; exit 1; }
H=(-H 'Content-Type: application/json' -H 'Accept: application/json')
A=(-H "Authorization: Bearer $TOKEN")
judul() { printf '\n===== %s =====\n' "$1"; }
jeda() { read -rp $'\n[Enter untuk lanjut] '; }

judul "1. Tanpa token (harapan: 401 problem+json + WWW-Authenticate)"
curl -s -i "${H[@]}" "$BASE/barang"
echo; jeda
judul "2. Ajukan permintaan (harapan: 201, status diajukan)"
R=$(curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan" -d '{"pemohon":"Budi Santoso","bagian":"Finance","items":[{"kode_barang":"ATK-001","jumlah":3}]}')
echo "$R"
NOMOR=$(echo "$R" | grep -o 'PRM-[0-9]*' | head -1)
jeda
judul "3. Isi tidak valid, jumlah 0 (harapan: 422 problem+json)"
curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan" -d '{"pemohon":"Budi Santoso","bagian":"Finance","items":[{"kode_barang":"ATK-001","jumlah":0}]}'
echo; jeda
judul "4. Serahkan sebelum disetujui (harapan: 409 permintaan-belum-disetujui)"
curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan/$NOMOR/penyerahan" -d '{}'
echo; jeda
judul "5. Setujui $NOMOR (harapan: 200, status disetujui; stok belum berkurang)"
curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan/$NOMOR/persetujuan" -d '{"catatan":"Disetujui"}'
echo; jeda
judul "6. Serahkan barang (harapan: 200, status diserahkan; stok berkurang 3)"
curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan/$NOMOR/penyerahan" -d '{}'
echo; jeda
judul "7. Setujui lagi (harapan: 409 permintaan-sudah-diproses)"
curl -s -i "${H[@]}" "${A[@]}" -X POST "$BASE/permintaan/$NOMOR/persetujuan" -d '{}'
echo
