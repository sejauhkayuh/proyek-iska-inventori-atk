#!/usr/bin/env bash
# Demo API Inventori ATK: satu skenario berhasil dan beberapa galat Problem Details.
BASE=${BASE:-http://localhost/api/v1}
H=(-H 'Content-Type: application/json' -H 'Accept: application/json')
KODE="ATK-$((RANDOM % 900 + 100))"

judul() { printf '\n\n===== %s =====\n' "$1"; }
panggil() { curl -s -i "${H[@]}" "$@"; echo; }
jeda() { read -rp $'\n[Tekan Enter untuk lanjut] '; }

judul "1. Tambah barang $KODE (harapan: 201 + Location)"
panggil -X POST "$BASE/barang" -d "{\"kode\":\"$KODE\",\"nama\":\"Kertas A4 80 gram\",\"satuan\":\"rim\",\"stok_minimum\":5}"
jeda

judul "2. Tambah barang tanpa nama (harapan: 422 problem+json)"
panggil -X POST "$BASE/barang" -d '{"kode":"ATK-003","satuan":"pcs","stok_minimum":5}'
jeda

judul "3. Barang tidak ada (harapan: 404 problem+json)"
panggil "$BASE/barang/ATK-999"
jeda

judul "4. Tambah stok +10 (harapan: 200, stok 10)"
panggil -X POST "$BASE/barang/$KODE/penyesuaian-stok" -d '{"perubahan":10,"alasan":"barang_masuk"}'
jeda

judul "5. Ajukan permintaan 7 buah (harapan: 201 + Location)"
R=$(panggil -X POST "$BASE/permintaan" -d "{\"pemohon\":\"Budi Santoso\",\"bagian\":\"Finance\",\"kode_barang\":\"$KODE\",\"jumlah\":7}")
echo "$R"
NOMOR=$(echo "$R" | grep -o 'PRM-[0-9]*' | head -1)
echo ">> nomor permintaan: $NOMOR"
jeda

judul "6. Setujui $NOMOR (harapan: 200, status disetujui)"
panggil -X POST "$BASE/permintaan/$NOMOR/persetujuan" -d '{"disetujui_oleh":"Petugas Gudang"}'
jeda

judul "7. Setujui $NOMOR lagi (harapan: 409 permintaan-sudah-diproses)"
panggil -X POST "$BASE/permintaan/$NOMOR/persetujuan" -d '{"disetujui_oleh":"Petugas Gudang"}'
jeda

judul "8. Ajukan 99 buah lalu setujui (harapan: 409 stok-tidak-cukup)"
R2=$(panggil -X POST "$BASE/permintaan" -d "{\"pemohon\":\"Budi Santoso\",\"bagian\":\"Finance\",\"kode_barang\":\"$KODE\",\"jumlah\":99}")
NOMOR2=$(echo "$R2" | grep -o 'PRM-[0-9]*' | head -1)
panggil -X POST "$BASE/permintaan/$NOMOR2/persetujuan" -d '{"disetujui_oleh":"Petugas Gudang"}'
jeda

judul "9. Cek stok akhir $KODE (harapan: stok 3)"
panggil "$BASE/barang/$KODE"

echo
echo "Selesai. Lanjut: outbox:relay lalu consumer notifikasi (lihat README)."
