# Fase 2: Pembelian, Penerimaan, dan Retur ke Supplier

Fase 2 melengkapi siklus persediaan dari sisi **barang masuk**. Fase 1 mengeluarkan barang lewat permintaan ATK; Fase 2 memasukkan barang lewat pembelian ke supplier, mencatat barang yang datang (sebagian atau penuh), dan mengembalikan barang yang tidak layak. Semua perubahan stok tetap lewat `StokService`, sehingga buku transaksi, audit log, dan event stok berlaku sama untuk barang masuk, keluar, dan retur.

## Alur status pesanan

```
draf --pemesanan--> dipesan --penerimaan--> diterima_sebagian --penerimaan--> selesai
 |                    |
 +----pembatalan------+--> dibatalkan        (hanya bila belum ada barang diterima)

diterima_sebagian / selesai --retur--> stok berkurang (status pesanan tidak berubah)
```

## Endpoint (`/api/v1`)

| Metode | Path | Scope | Keterangan |
|---|---|---|---|
| GET | `/pembelian`, `/pembelian/{nomor}` | `atk:laporan` | Daftar (filter `status`, `supplier_id`) dan detail pesanan |
| POST | `/pembelian` | `atk:kelola` | Buat pesanan (draf) |
| POST | `/pembelian/{nomor}/pemesanan` | `atk:kelola` | draf menjadi dipesan |
| POST | `/pembelian/{nomor}/pembatalan` | `atk:kelola` | Batalkan draf atau dipesan |
| POST | `/pembelian/{nomor}/penerimaan` | `atk:kelola` | Catat barang datang; stok bertambah |
| POST | `/pembelian/{nomor}/retur` | `atk:kelola` | Retur ke supplier; stok berkurang |
| GET | `/penerimaan`, `/penerimaan/{nomor}` | `atk:laporan` | Daftar (filter `pesanan`) dan detail |
| GET | `/retur`, `/retur/{nomor}` | `atk:laporan` | Daftar (filter `pesanan`) dan detail |
| GET | `/supplier-aktif` | `atk:laporan` | Supplier aktif untuk pilihan di formulir pesanan |

Tidak ada scope baru, jadi konfigurasi Keycloak tidak berubah. Kontrak lengkap ada di `inventori-atk/openapi.yaml` (versi 1.3.0).

## Aturan bisnis

- Pesanan hanya ke supplier aktif, berisi barang aktif, tanpa barang ganda.
- Penerimaan per barang tidak boleh melebihi sisa pesanan (422); penerimaan sebagian diperbolehkan.
- Retur per barang tidak boleh melebihi diterima dikurangi sudah diretur (422), dan stok harus cukup. Bila barang sudah diserahkan ke departemen, retur ditolak 409 dan tidak ada yang berubah.
- Status dokumen yang tidak sesuai menghasilkan 409 (`konflik-pembelian`).
- Setiap operasi mengubah data, stok, outbox, dan audit log dalam satu transaksi.

## Event (outbox, exchange `atk.events`)

| Routing key | Kapan |
|---|---|
| `pembelian.dipesan` | Pesanan dikirim ke supplier |
| `pembelian.dibatalkan` | Pesanan yang sudah dipesan dibatalkan |
| `pembelian.diterima` | Penerimaan dicatat |
| `retur.dibuat` | Retur dicatat |
| `stok.barang_masuk`, `stok.retur_supplier` | Dari `StokService` pada setiap perubahan stok |

Belum ada queue pelanggan untuk `pembelian.*` dan `retur.*` (notifikasi pembelian di luar lingkup); exchange menerimanya dan pelanggan baru dapat ditambahkan tanpa mengubah Layanan Inventori. Rincian payload ada di `docs/kontrak-event.md`.

## Menjalankan

```bash
git pull
cd inventori-atk
./vendor/bin/sail artisan migrate      # enam tabel baru, aditif
./vendor/bin/sail artisan test         # 93 test lulus (662 assertion)
```

UI ada di `ui-atk/` (menu **Pembelian**, **Penerimaan**, **Retur**). Untuk demo: login sebagai `purchasing` atau `superadmin` dan tambah satu supplier (menu Supplier); login sebagai `gudang` untuk membuat pesanan, memesan, menerima barang, lalu retur. `kepala` dan `auditor` dapat melihat tanpa tombol tindakan.

Instalasi lama dapat dimutakhirkan dengan `bash inventori-atk/terapkan-fase2.sh` (dari folder `inventori-atk`) lalu `bash terapkan-ui-fase2.sh` (dari root repositori).

## Pengujian

`inventori-atk/tests/Feature/PembelianTest.php` (10 test): alur lengkap pesanan, penerimaan sebagian, dan selesai; penerimaan melebihi sisa (422) dan sebelum dipesan (409); pembatalan; retur mengurangi stok dan tercatat; retur melebihi diterima (422); retur saat stok terpakai (409, atomik); supplier nonaktif (422); daftar supplier aktif.

## Keterbatasan

- Pesanan dibuat dan dikirim petugas gudang tanpa tahap persetujuan; harga satuan diisi manual.
- Retur tidak mengubah status pesanan dan belum menerbitkan nota kredit.
- Belum ada notifikasi untuk event pembelian dan retur.
- `PembelianTest` menguji aturan bisnis dengan middleware autentikasi dilewati; pemetaan scope pada route pembelian belum masuk `OtorisasiPeranTest`.
