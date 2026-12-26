# Peran dan Hak Akses

Keycloak menyimpan akun dan **peran** (realm role). Saat token diterbitkan, Keycloak menerjemahkan peran menjadi **scope** di dalam token;
API memeriksa scope pada setiap permintaan (401 bila tanpa token, 403 bila scope kurang). Menyembunyikan menu di UI hanya kemudahan, bukan pengamanan.
Seseorang boleh memiliki lebih dari satu peran (hak aksesnya digabung), misalnya Petugas Gudang yang juga mengajukan ATK memiliki peran `petugas_gudang` dan `karyawan`.

## Peran

| Peran (Keycloak) | Nama di aplikasi | Tanggung jawab |
| --- | --- | --- |
| `super_admin` | Super Admin | Mengelola akun, peran, konfigurasi, dan master data. **Tidak** berwenang menyetujui permintaan atau mengubah stok |
| `admin_purchasing` | Admin Purchasing | Mengelola supplier dan master data; (Fase 2) permintaan pembelian, penawaran, dan PO |
| `kepala_purchasing` | Kepala Purchasing | Menyetujui atau menolak permintaan (dan pembelian pada Fase 2); melihat laporan dan audit |
| `petugas_gudang` | Petugas Gudang | Mengelola barang dan stok, menyerahkan barang, melihat laporan |
| `karyawan` | Karyawan | Melihat katalog ATK, mengajukan, membatalkan, dan memantau permintaan sendiri |
| `auditor` | Auditor/Manajemen | Melihat laporan, buku transaksi, dan audit log tanpa mengubah data |
| `petugas` | (lama) | Dipertahankan agar akun lama tetap berfungsi; setara `petugas_gudang`. Pindahkan akun ke `petugas_gudang` secara bertahap |

Super Admin dan Kepala Purchasing sengaja dipisah: persetujuan tidak otomatis ada pada administrator sistem.

## Scope

| Scope | Arti |
| --- | --- |
| `atk:baca` | Membaca barang, data master dasar (kategori, departemen, lokasi), dan permintaan (milik sendiri bila bukan petugas/penyetuju/laporan) |
| `atk:ajukan` | Mengajukan dan membatalkan permintaan sendiri |
| `atk:setujui` | Menyetujui atau menolak permintaan |
| `atk:kelola` | Menambah dan mengubah barang, menyesuaikan stok, menyerahkan barang |
| `atk:master` | Mengelola kategori, departemen, dan lokasi |
| `atk:supplier` | Mengelola supplier |
| `atk:laporan` | Dashboard, laporan persediaan, dan buku transaksi |
| `atk:audit` | Membaca audit log |

## Pemetaan peran ke scope

| Scope | super_admin | admin_purchasing | kepala_purchasing | petugas_gudang | karyawan | auditor |
| --- | :---: | :---: | :---: | :---: | :---: | :---: |
| atk:baca | ya | ya | ya | ya | ya | ya |
| atk:ajukan | | | | | ya | |
| atk:setujui | | | ya | | | |
| atk:kelola | | | | ya | | |
| atk:master | ya | ya | | ya | | |
| atk:supplier | ya | ya | ya | | | |
| atk:laporan | ya | ya | ya | ya | | ya |
| atk:audit | ya | | ya | | | ya |

## Hak akses per fitur

| Fitur / endpoint | Scope | Boleh |
| --- | --- | --- |
| Katalog barang `GET /v1/barang` | atk:baca | semua peran |
| Ajukan permintaan `POST /v1/permintaan` | atk:ajukan | karyawan |
| Batalkan permintaan sendiri `POST /v1/permintaan/{nomor}/pembatalan` | atk:ajukan | karyawan (pemohonnya sendiri) |
| Lihat permintaan `GET /v1/permintaan` | atk:baca | karyawan: milik sendiri; petugas gudang, kepala, purchasing, auditor, super admin: semua |
| Setujui / tolak `POST .../persetujuan`, `.../penolakan` | atk:setujui | kepala purchasing |
| Serahkan barang `POST .../penyerahan` | atk:kelola | petugas gudang |
| Tambah/ubah barang, sesuaikan stok | atk:kelola | petugas gudang |
| Kategori, departemen, lokasi (tulis) | atk:master | petugas gudang, admin purchasing, super admin |
| Supplier | atk:supplier | admin purchasing, kepala purchasing, super admin |
| Dashboard, laporan, buku transaksi | atk:laporan | semua selain karyawan |
| Audit log | atk:audit | auditor, kepala purchasing, super admin |

Matriks ini diuji otomatis oleh `OtorisasiPeranTest` (setiap peran dicoba pada setiap endpoint).

## Akun demo

Hanya untuk percobaan. **Ganti semua kata sandi dan hapus akun demo sebelum dipakai operasional.**

| Username | Kata sandi | Peran |
| --- | --- | --- |
| `budi`, `sari` | `Budi-12345`, `Sari-12345` | karyawan |
| `gudang` | `Gudang-12345` | petugas_gudang |
| `purchasing` | `Purchasing-12345` | admin_purchasing |
| `kepala` | `Kepala-12345` | kepala_purchasing |
| `auditor` | `Auditor-12345` | auditor |
| `superadmin` | `Superadmin-12345` | super_admin |
| `tamu` | `Tamu-12345` | (tanpa peran: dapat login, semua data ditolak 403) |

## Mengubah peran seseorang

Di Keycloak Admin Console (`http://localhost:8080`, realm **atk**): Users, pilih pengguna, tab **Role mapping**, **Assign role**, pilih peran realm.
Perubahan berlaku pada token berikutnya (token berlaku 5 menit; minta login ulang bila perlu). Akun yang dibuat lewat Admin Console hilang bila container Keycloak
dibuat ulang (penyimpanan Keycloak belum permanen; lihat Fase 3 pada README-FASE1.md). Untuk akun yang harus bertahan, tambahkan ke `inventori-atk/keycloak/realm-atk.json`.

## Kebijakan persetujuan permintaan

Diatur di `inventori-atk/.env`:

| Nilai | Arti |
| --- | --- |
| `ATK_PERSETUJUAN_PERMINTAAN=wajib` (bawaan) | Permintaan harus disetujui Kepala Purchasing sebelum gudang menyerahkan barang |
| `ATK_PERSETUJUAN_PERMINTAAN=otomatis` | Permintaan langsung berstatus disetujui saat diajukan (disetujui oleh "sistem"); gudang tetap menyerahkan barang |

Setelah mengubah `.env`: `cd inventori-atk && ./vendor/bin/sail artisan config:clear`.

## Fase 2: pembelian, penerimaan, dan retur

Tidak ada scope baru. Route baru memakai scope yang sudah ada.

| Fitur / endpoint | Scope | Peran |
|---|---|---|
| Buat, pesan, batalkan pesanan; terima barang; retur ke supplier | `atk:kelola` | Petugas Gudang |
| Lihat pembelian, penerimaan, retur; `GET /v1/supplier-aktif` | `atk:laporan` | Petugas Gudang, Kepala Purchasing, Admin Purchasing, Auditor, Super Admin |

Tombol tindakan di UI hanya tampil untuk pemilik `atk:kelola`; API tetap menolak dengan 403 bila scope tidak dimiliki.
