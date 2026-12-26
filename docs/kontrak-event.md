# Kontrak Event — Inventori ATK PT Ina Nata Boga

Semua event diterbitkan oleh **Layanan Inventori ATK** (`inventori-atk`) ke exchange
`atk.events` (tipe **topic**, durable) dan diterima oleh **Layanan Notifikasi**
(`layanan-notifikasi`). Pesan berformat JSON, `delivery_mode` persistent.

Setiap pesan membawa properti AMQP: `message_id` (UUID, kunci idempotensi), `type` (nama event),
dan `timestamp`. Nama event berbentuk lampau karena menyatakan fakta yang sudah terjadi.
Perubahan kontrak bersifat **aditif**: field baru boleh ditambahkan, field yang ada tidak diubah nama atau tipenya.

## Event

| Event | Exchange | Routing key | Penerbit | Penerima |
| --- | --- | --- | --- | --- |
| PermintaanAtkDiajukan | atk.events | `permintaan.diajukan` | inventori-atk | layanan-notifikasi (queue `notifikasi.permintaan`) |
| PermintaanAtkDisetujui | atk.events | `permintaan.disetujui` | inventori-atk | layanan-notifikasi (queue `notifikasi.permintaan`) |
| PermintaanAtkDitolak | atk.events | `permintaan.ditolak` | inventori-atk | layanan-notifikasi (queue `notifikasi.permintaan`) |
| PermintaanAtkDiserahkan | atk.events | `permintaan.diserahkan` | inventori-atk | layanan-notifikasi (queue `notifikasi.permintaan`) |
| StokDisesuaikan | atk.events | `stok.barang_masuk`, `stok.barang_keluar`, `stok.koreksi` | inventori-atk | layanan-notifikasi (queue `notifikasi.stok`) |

Siklus permintaan: `diajukan` -> `disetujui` -> `diserahkan`, atau `ditolak`. Perubahan Fase 1: **persetujuan tidak lagi mengurangi stok**;
stok berkurang saat barang **diserahkan** (event `PermintaanAtkDiserahkan` dan satu `StokDisesuaikan` per barang).

## Payload

**Field umum permintaan** (ada pada PermintaanAtkDiajukan dan PermintaanAtkDisetujui; sebagian pada event lain)

| Field | Tipe | Keterangan |
| --- | --- | --- |
| nomor | string | Nomor permintaan, mis. `PRM-0001` |
| kode_barang | string | Barang pertama (dipertahankan untuk konsumen lama) |
| jumlah | integer | Jumlah barang pertama (dipertahankan untuk konsumen lama) |
| items | array | Seluruh barang: `[{kode_barang: string, jumlah: integer}]` |
| pemohon | string | Nama pemohon |
| bagian | string | Departemen pemohon |
| terjadi_pada | string (date-time) | Waktu kejadian, ISO 8601 |

Field tambahan per event:

| Event | Field tambahan |
| --- | --- |
| PermintaanAtkDisetujui | `disetujui_oleh` (string): username penyetuju, atau `sistem` bila kebijakan persetujuan otomatis |
| PermintaanAtkDitolak | `ditolak_oleh` (string), `alasan` (string) |
| PermintaanAtkDiserahkan | `diserahkan_oleh` (string) |

**StokDisesuaikan**

| Field | Tipe | Keterangan |
| --- | --- | --- |
| kode | string | Kode barang |
| perubahan | integer | Positif menambah, negatif mengurangi |
| alasan | string | `barang_masuk`, `barang_keluar`, atau `koreksi` |
| stok_sesudah | integer | Stok setelah penyesuaian |
| stok_minimum | integer | Batas stok menipis barang tersebut |
| oleh | string | Pelaku: username pegawai, atau `klien:<id>` untuk service account |
| terjadi_pada | string (date-time) | Waktu kejadian, ISO 8601 |

## Topologi

| Queue | Binding | Dead letter | Consumer |
| --- | --- | --- | --- |
| `notifikasi.permintaan` | `permintaan.*` | `atk.dlx` (fanout) -> `notifikasi.permintaan.dlq` | `php artisan notifikasi:permintaan` |
| `notifikasi.stok` | `stok.*` | tidak ada (pesan boleh dibuang) | `php artisan notifikasi:stok` |

Consumer Layanan Notifikasi **harus diperbarui bersama Fase 1**: routing key `permintaan.diserahkan` dan `permintaan.ditolak` hanya dikenali
oleh versi handler baru; versi lama akan menolaknya ke DLQ.

## Jaminan pengiriman

- **At-least-once.** Penerbit memakai *transactional outbox*: pesan dicatat di tabel `outbox` pada transaksi
  basis data yang sama dengan perubahan data, lalu diterbitkan oleh `php artisan outbox:relay`.
  Bila RabbitMQ mati, pesan menunggu di outbox dan dikirim setelah broker pulih. Pesan bisa terkirim lebih dari sekali.
- **Idempoten.** Consumer mencatat `message_id` di tabel `log_notifikasi` (unik); pesan duplikat dilewati.
- **Urutan.** Relay mengirim urut `id` dan berhenti di pesan pertama yang gagal.
- **Pesan tidak valid** (JSON rusak, field wajib hilang, tanpa `message_id`) ditolak tanpa requeue dan masuk DLQ.

## Fase 2: pembelian, penerimaan, dan retur

Event berikut diterbitkan lewat outbox yang sama (exchange `atk.events`, topic, durable) dan mengikuti aturan yang sama: `message_id` unik, `delivery_mode` persistent, perubahan bersifat aditif. Belum ada queue pelanggan untuk `pembelian.*` dan `retur.*`.

| Event | Routing key | Penerbit | Pelanggan | Isi pokok |
|---|---|---|---|---|
| PembelianDipesan | `pembelian.dipesan` | Inventori | belum ada | `nomor`, `status`, `supplier{kode,nama}`, `items[kode_barang,jumlah_dipesan,jumlah_diterima,jumlah_diretur,harga_satuan]`, `dipesan_oleh`, `terjadi_pada` |
| PembelianDibatalkan | `pembelian.dibatalkan` | Inventori | belum ada | field umum + `dibatalkan_oleh` (hanya untuk pesanan yang sudah dipesan) |
| BarangDiterima | `pembelian.diterima` | Inventori | belum ada | field umum + `penerimaan`, `no_surat_jalan`, `diterima[kode_barang,jumlah]`, `diterima_oleh` |
| ReturSupplierDibuat | `retur.dibuat` | Inventori | belum ada | field umum + `retur`, `alasan`, `diretur[kode_barang,jumlah]`, `dibuat_oleh` |
| StokDisesuaikan | `stok.barang_masuk`, `stok.retur_supplier` | Inventori | Notifikasi (`notifikasi.stok`, binding `stok.*`) | seperti event stok sebelumnya; alasan baru `retur_supplier` |

Field umum: `nomor` (nomor pesanan), `status`, `supplier`, `items`, `terjadi_pada` (ISO 8601).
