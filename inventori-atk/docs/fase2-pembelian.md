# Fase 2: Pembelian, Penerimaan, dan Retur

Fase 2 melengkapi siklus persediaan: barang masuk dari supplier (pembelian dan penerimaan), selain barang keluar ke
departemen (permintaan ATK, Fase 1). Semua perubahan stok tetap lewat `StokService`, sehingga selalu punya jejak di
buku transaksi (`riwayat_stok`), audit log, dan outbox.

## Status pesanan pembelian

```
draf --pemesanan--> dipesan --penerimaan--> diterima_sebagian --penerimaan--> selesai
 |                    |
 +----pembatalan------+--> dibatalkan        (hanya bila belum ada barang diterima)

diterima_sebagian / selesai --retur--> (status tidak berubah; stok berkurang)
```

## Endpoint (`/api/v1`)

| Metode | Path | Scope | Keterangan |
|---|---|---|---|
| GET | `/pembelian`, `/pembelian/{nomor}` | `atk:laporan` | Daftar dan detail pesanan. Filter `?status=`, `?supplier_id=` |
| POST | `/pembelian` | `atk:kelola` | Buat pesanan (status draf) |
| POST | `/pembelian/{nomor}/pemesanan` | `atk:kelola` | draf menjadi dipesan |
| POST | `/pembelian/{nomor}/pembatalan` | `atk:kelola` | Batalkan draf atau dipesan |
| POST | `/pembelian/{nomor}/penerimaan` | `atk:kelola` | Catat barang datang, stok bertambah |
| GET | `/penerimaan`, `/penerimaan/{nomor}` | `atk:laporan` | Daftar dan detail penerimaan. Filter `?pesanan=` |
| POST | `/pembelian/{nomor}/retur` | `atk:kelola` | Retur ke supplier, stok berkurang |
| GET | `/retur`, `/retur/{nomor}` | `atk:laporan` | Daftar dan detail retur. Filter `?pesanan=` |
| GET | `/supplier-aktif` | `atk:laporan` | Supplier aktif untuk pilihan di formulir pesanan |

Tidak ada scope baru, jadi konfigurasi Keycloak tidak perlu diubah.

## Aturan bisnis

- Pesanan hanya boleh ke supplier aktif, berisi barang aktif, tanpa barang ganda.
- Penerimaan per barang tidak boleh melebihi sisa pesanan; penerimaan parsial diperbolehkan.
- Retur per barang tidak boleh melebihi (diterima dikurangi sudah diretur), dan stok harus cukup (barang yang sudah
  diserahkan ke departemen tidak bisa diretur). Bila gagal, seluruh transaksi dibatalkan.
- Pelanggaran status dokumen menghasilkan 409 (`konflik-pembelian`); data tidak valid menghasilkan 422.

## Event outbox (RabbitMQ)

| Routing key | Jenis | Kapan |
|---|---|---|
| `pembelian.dipesan` | PembelianDipesan | Pesanan dikirim ke supplier |
| `pembelian.dibatalkan` | PembelianDibatalkan | Pesanan yang sudah dipesan dibatalkan |
| `pembelian.diterima` | BarangDiterima | Penerimaan dicatat |
| `retur.dibuat` | ReturSupplierDibuat | Retur dicatat |
| `stok.barang_masuk` / `stok.retur_supplier` | StokDisesuaikan | Dari `StokService`, tiap perubahan stok |

Alasan stok baru di buku transaksi: `retur_supplier` (penerimaan memakai alasan yang sudah ada, `barang_masuk`).
