# Fase 1 — Dari Aplikasi Permintaan ke Manajemen Gudang

Fase 1 mengubah aplikasi permintaan dan stok ATK dasar menjadi fondasi manajemen gudang Purchasing/ATK:
enam peran dengan pemisahan kewenangan, master data, siklus permintaan yang dapat dipertanggungjawabkan, dashboard, laporan persediaan, dan audit log.
Instalasi yang sudah berjalan (Docker, database, Keycloak, RabbitMQ) **dipertahankan**; semua perubahan database bersifat aditif dan data lama tidak dihapus.

## Cakupan Fase 1 dan rencana berikutnya

| Kebutuhan | Status |
| --- | --- |
| Enam peran (Super Admin, Admin Purchasing, Kepala Purchasing, Petugas Gudang, Karyawan, Auditor) dengan pemisahan kewenangan | **Fase 1** |
| Login Keycloak, otorisasi di backend (bukan hanya menu), rate limiting | Sudah ada, diperluas |
| Master data: barang (kategori, lokasi, stok minimum, aktif), kategori, departemen, lokasi, supplier | **Fase 1** |
| Permintaan ATK: banyak barang, departemen, persetujuan pejabat, pemeriksaan stok dan penyerahan oleh gudang, tolak/batal | **Fase 1** |
| Pengaturan minimum stok per barang dan peringatan stok menipis | **Fase 1** |
| Dashboard (stok, permintaan, barang masuk/keluar, stok menipis) | **Fase 1** |
| Laporan: stok saat ini, kartu stok, mutasi, pemakaian per departemen, unduh CSV; buku transaksi | **Fase 1** |
| Audit trail (siapa, apa, kapan) dan halaman Audit Log | **Fase 1** |
| Backup database sebelum perubahan struktur, dan pemulihan | **Fase 1** (`backup-db.sh`, `restore-db.sh`) |
| Pembelian: permintaan pembelian, perbandingan penawaran supplier, purchase order, persetujuan PO | Fase 2 |
| Penerimaan barang berdasarkan PO (termasuk penerimaan sebagian), stok bertambah setelah disahkan | Fase 2 |
| Retur (ke supplier dan dari karyawan) | Fase 2 |
| Kebutuhan stok kurang diteruskan otomatis ke Purchasing | Fase 2 |
| Stock opname (hitung fisik, selisih, pengesahan) | Fase 3 |
| Manajemen pengguna di dalam aplikasi (akun, peran, aktif/nonaktif lewat Keycloak Admin API) | Fase 3 |
| Laporan pembelian dan nilai persediaan | Fase 3 |
| Penguatan operasional: penyimpanan Keycloak permanen, relay outbox sebagai layanan, HTTPS, backup terjadwal | Fase 3 |

Pembagian per fase disengaja: tiap fase diuji dan dijalankan di atas data nyata sebelum fase berikutnya, sesuai prinsip pengembangan bertahap.

## Alur kerja Fase 1

```
Karyawan ajukan  ->  Kepala Purchasing setujui/tolak  ->  Petugas Gudang periksa stok dan serahkan  ->  stok berkurang, buku transaksi dan audit tercatat
   (diajukan)               (disetujui / ditolak)                  (diserahkan)
```

| Status | Arti | Siapa yang mengubah |
| --- | --- | --- |
| `diajukan` | Menunggu persetujuan | Karyawan (pengaju) |
| `disetujui` | Disetujui, belum diserahkan; **stok belum berkurang** | Kepala Purchasing |
| `diserahkan` | Barang sudah diserahkan; stok berkurang | Petugas Gudang |
| `ditolak` | Ditolak dengan alasan (terlihat oleh pemohon) | Kepala Purchasing |
| `dibatalkan` | Dibatalkan pemohon selama masih `diajukan` | Karyawan (pengaju) |

Aturan yang dijaga backend:

- Penyerahan hanya untuk permintaan `disetujui`, dan **semua barang harus cukup stok** (semua atau tidak sama sekali); stok tidak pernah negatif.
- Perubahan stok, riwayat stok (buku transaksi), event, dan audit log tersimpan **dalam satu transaksi**; salah satu gagal berarti semuanya batal.
- Dua orang yang bersamaan memproses permintaan yang sama tidak dapat memotong stok dua kali (penguncian baris).
- Setiap tindakan memiliki pelaku (username) dan waktu; peran tidak dapat saling mengambil tugas (diuji otomatis).
- Kebijakan persetujuan dapat diubah menjadi otomatis lewat `ATK_PERSETUJUAN_PERMINTAAN` di `.env` (lihat docs/peran-dan-akses.md).

## Yang terjadi pada data lama

Migrasi hanya **menambah** tabel dan kolom (semua kolom baru boleh kosong). Tidak ada tabel atau baris yang dihapus.

| Data lama | Perlakuan |
| --- | --- |
| Barang dan stok | Tidak berubah. Barang lama otomatis berstatus aktif; kategori dan lokasi dapat diisi kemudian |
| Riwayat stok | Tidak berubah. Kolom pelaku dan nomor permintaan tetap |
| Permintaan lama dengan nilai `bagian` | Setiap nilai `bagian` dijadikan data departemen dan permintaan dihubungkan ke sana (kolom `bagian` tetap ada) |
| Permintaan lama (satu barang) | Dibuatkan satu baris item permintaan; kolom lama `kode_barang` dan `jumlah` tetap terisi |
| Permintaan lama berstatus `disetujui` | Pada alur lama, persetujuan sekaligus mengurangi stok. Karena itu dipetakan ke status baru `diserahkan` (stok memang sudah berkurang). Diuji oleh `MigrasiDataLamaTest` |
| Permintaan lama `diajukan` | Tetap `diajukan` dan menunggu Kepala Purchasing |
| Outbox, log notifikasi | Tidak berubah |

## Menerapkan Fase 1

Prasyarat: layanan inventori sudah menyala (`cd inventori-atk && ./vendor/bin/sail up -d`). Semua perintah di terminal Ubuntu (WSL).

```bash
# 1. Ekstrak paket ke folder repositori (tidak menyentuh .env, database, atau volume Docker)
tar -xzf /mnt/c/Users/<nama>/Downloads/proyek-iska-fase1.tar.gz -C ~/proyek-iska

# 2. Terapkan dengan aman: backup -> test -> migrasi -> data master awal
cd ~/proyek-iska
bash terapkan-fase1.sh
```

Skrip berhenti bila ada langkah yang gagal, dan **migrasi database asli baru dijalankan setelah semua test lulus** (test memakai SQLite di memori).
Urutan di dalamnya:

1. Memeriksa layanan menyala.
2. **Backup database** ke `backup/db-<waktu>.sql.gz` (folder ini tidak masuk Git).
3. Menambah `ATK_PERSETUJUAN_PERMINTAAN=wajib` ke `.env`.
4. Menjalankan seluruh test kedua layanan.
5. `migrate` (aditif) dan `atk:master-awal` (mengisi contoh kategori, lokasi, departemen **hanya bila tabelnya masih kosong**).
6. Menanyakan apakah container Keycloak dibuat ulang agar peran dan akun baru diimpor. Akun yang pernah dibuat manual di Admin Console akan hilang; catat dulu bila ada.

Setelah selesai:

- Restart consumer notifikasi agar memakai handler baru: hentikan (`Ctrl+C`) lalu jalankan lagi `./vendor/bin/sail artisan notifikasi:permintaan` di `layanan-notifikasi/`.
  Tanpa ini, event `permintaan.diserahkan` dan `permintaan.ditolak` ditolak ke DLQ.
- Pastikan relay berjalan: `./vendor/bin/sail artisan outbox:relay --terus` di `inventori-atk/`.
- Buka `http://localhost:3000` dan masuk dengan akun demo (docs/peran-dan-akses.md).

### Membatalkan (rollback)

```bash
bash restore-db.sh backup/db-<waktu>.sql.gz     # mengembalikan isi database ke saat sebelum Fase 1
```
Lalu kembalikan kode dengan `git checkout -- .` dan `git clean -fd` pada folder yang diubah (atau pulihkan dari commit sebelumnya). Berkas backup tidak dihapus oleh skrip apa pun.

## Panduan singkat per peran

| Peran | Yang dilakukan di aplikasi |
| --- | --- |
| Karyawan | **Ajukan Permintaan**: pilih departemen, tambahkan beberapa barang dan jumlah, kirim. **Permintaan Saya**: pantau status, lihat alasan bila ditolak, batalkan selama masih diajukan |
| Kepala Purchasing | **Dashboard** menampilkan jumlah permintaan menunggu. **Permintaan**: Setujui (dengan catatan) atau Tolak (dengan alasan). **Audit Log**, **Laporan**, **Supplier** |
| Petugas Gudang | **Permintaan**: tombol **Serahkan** untuk permintaan disetujui (stok berkurang). **Barang & Stok**: tambah/ubah barang, kategori, lokasi, stok minimum, penyesuaian stok. **Buku Transaksi**, **Laporan**, **Master Data** |
| Admin Purchasing | **Supplier** dan **Master Data**; **Laporan**; (Fase 2) pembelian |
| Auditor | **Dashboard**, **Laporan**, **Buku Transaksi**, **Audit Log** (hanya membaca) |
| Super Admin | **Master Data**, **Supplier**, **Audit Log**, **Laporan**; akun dan peran dikelola di Keycloak (Fase 3: di dalam aplikasi) |

Laporan dapat diunduh sebagai CSV (UTF-8, terbaca di Excel; sel yang diawali `=`, `+`, `-`, `@` diamankan dari CSV injection).

## Pengujian

```bash
cd inventori-atk && ./vendor/bin/sail artisan test
cd ../layanan-notifikasi && ./vendor/bin/sail artisan test
```

| Berkas test | Yang diuji |
| --- | --- |
| `OtorisasiPeranTest` | Matriks hak akses enam peran pada setiap endpoint (403 bila bukan haknya) |
| `AlurPermintaanTest` | Alur karyawan -> kepala -> gudang, pembatalan, penolakan, kebijakan otomatis, barang nonaktif, visibilitas data |
| `PermintaanApiTest`, `OutboxTest` | Siklus permintaan, stok tidak negatif, semua-atau-tidak-sama-sekali, event lewat outbox |
| `MasterDataTest`, `BarangLanjutanTest` | Master data, validasi, penghapusan yang ditolak bila masih dipakai, ubah/nonaktifkan barang |
| `LaporanTest` | Dashboard, laporan stok, kartu stok, mutasi, pemakaian per departemen, CSV, audit log |
| `MigrasiDataLamaTest` | Pemetaan data lama tanpa kehilangan data, dan aman dijalankan ulang |
| `AutentikasiTest` | Token, kedaluwarsa, tanda tangan, audience, rate limiting |

## Pemecahan masalah

| Gejala | Penyebab umum | Solusi |
| --- | --- | --- |
| `terapkan-fase1.sh` berhenti di langkah test | Ada test yang gagal; database asli belum diubah | Kirim pesan galat; jangan lanjut migrasi manual |
| Backup kosong / gagal | Container mysql tidak menyala, atau `DB_CONNECTION` bukan mysql/sqlite | `sail up -d`; periksa `.env` |
| Login berhasil tetapi menu kosong | Akun belum memiliki peran, atau Keycloak belum dibuat ulang dengan realm baru | Tetapkan peran di Keycloak; jalankan langkah 6 skrip |
| Peran baru tidak ada di Keycloak | Realm lama masih aktif (impor hanya saat realm belum ada) | Buat ulang container Keycloak (langkah 6) |
| Kepala Purchasing tidak melihat permintaan | Belum ada permintaan, atau peran belum `kepala_purchasing` | Periksa peran di Admin Console |
| Notifikasi `permintaan.diserahkan` masuk DLQ | Consumer notifikasi masih memakai kode lama | Restart consumer (lihat di atas) |
| Barang yang sudah ada tidak muncul di katalog karyawan | Barang nonaktif | Aktifkan di Barang & Stok (centang "Tampilkan nonaktif", lalu Ubah) |
| Sebelumnya `disetujui` kini `diserahkan` | Disengaja: status lama berarti stok sudah berkurang | Lihat tabel "Yang terjadi pada data lama" |
