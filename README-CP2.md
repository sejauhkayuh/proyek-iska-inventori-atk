# Checkpoint 2 — Autentikasi, Peran, dan UI

Melanjutkan Checkpoint 1: sistem inventori ATK PT Ina Nata Boga kini punya **login**, **peran**, dan **antarmuka web**.
Pengguna masuk lewat Keycloak (OAuth 2.0 + PKCE), UI mengirim token ke API, dan API menolak permintaan tanpa token (401) atau tanpa hak (403).

## Arsitektur

```mermaid
flowchart LR
    U["Pengguna<br/>(karyawan / petugas)"] --> UI["UI web<br/>nginx, port 3000"]
    UI -- "login: Authorization Code + PKCE" --> KC["Keycloak<br/>realm atk, port 8080"]
    UI -- "REST + Bearer token" --> API["Layanan Inventori ATK<br/>(Laravel)"]
    API -- "JWKS (kunci publik)" --> KC
    API -- "event lewat outbox + relay" --> MQ(("RabbitMQ"))
    MQ --> N["Layanan Notifikasi"]
```

| Komponen | Port | Fungsi |
| --- | --- | --- |
| UI web (`ui-atk/`) | 3000 | Login, ajukan permintaan, daftar permintaan, barang dan stok, buku transaksi |
| Keycloak | 8080 | Authorization server, akun pengguna, peran, penerbit token |
| Layanan Inventori ATK | 80 | Resource server: memeriksa token, scope, dan kepemilikan data |
| Layanan Notifikasi | 8081 | Consumer event (tidak berubah) |
| RabbitMQ | 15672 | Message broker (tidak berubah) |

UI **tidak** mengakses database; semua data lewat API.

## Menjalankan

Prasyarat sama dengan Checkpoint 1 (Docker Desktop, WSL Ubuntu). Keycloak ikut dijalankan oleh Sail, jadi pastikan port 8080 tidak dipakai aplikasi lain
(mis. Swagger UI). Dari folder root repositori:

```bash
bash siapkan-cp2.sh
```

Skrip ini menambah pengaturan ke `.env`, menyalakan Keycloak dan UI, memasang `firebase/php-jwt`, menjalankan migrasi dan seluruh test.
Keycloak butuh sekitar 30–60 detik untuk siap (cek `http://localhost:8080`). Lalu buka **http://localhost:3000**.

Kalau layanan Notifikasi dan RabbitMQ perlu dinyalakan juga, jalankan `./vendor/bin/sail up -d` di `layanan-notifikasi/` dan consumer-nya seperti pada README utama.

## Akun uji

Hanya untuk demo. Kata sandi ini tidak boleh dipakai di sistem sungguhan.

| Username | Kata sandi | Peran | Hak (scope) |
| --- | --- | --- | --- |
| `budi` | `Budi-12345` | karyawan | atk:baca, atk:ajukan |
| `sari` | `Sari-12345` | karyawan | atk:baca, atk:ajukan |
| `gudang` | `Gudang-12345` | petugas | atk:baca, atk:kelola |
| `tamu` | `Tamu-12345` | tanpa peran | tidak ada (bisa login, semua data ditolak 403) |

Admin Keycloak: `admin` / `admin` (`http://localhost:8080`). Klien `atk-skrip` (client credentials) dipakai skrip demo dan berperan karyawan dan petugas.
Akun dan peran didefinisikan di `inventori-atk/keycloak/realm-atk.json`; kata sandi disimpan Keycloak sebagai hash, bukan teks biasa.

## Peta akses

| Endpoint / halaman | Scope | karyawan | petugas | tanpa peran | tanpa token |
| --- | --- | --- | --- | --- | --- |
| `GET /v1/saya` | token sah | ya | ya | ya | 401 |
| `GET /v1/barang`, `GET /v1/barang/{kode}` | atk:baca | ya | ya | 403 | 401 |
| `GET /v1/permintaan` | atk:baca | milik sendiri | semua | 403 | 401 |
| `GET /v1/permintaan/{nomor}` | atk:baca | milik sendiri (milik orang lain 403) | semua | 403 | 401 |
| `POST /v1/permintaan` | atk:ajukan | ya | 403 | 403 | 401 |
| `POST /v1/barang` | atk:kelola | 403 | ya | 403 | 401 |
| `POST /v1/barang/{kode}/penyesuaian-stok` | atk:kelola | 403 | ya | 403 | 401 |
| `POST /v1/permintaan/{nomor}/persetujuan` | atk:kelola | 403 | ya | 403 | 401 |
| `GET /v1/riwayat-stok` (buku transaksi) | atk:kelola | 403 | ya | 403 | 401 |

| Halaman UI | karyawan | petugas |
| --- | --- | --- |
| Ajukan Permintaan | ya | disembunyikan |
| Permintaan Saya / Permintaan Masuk | milik sendiri | semua, dengan tombol Setujui |
| Barang & Stok | disembunyikan | ya |
| Buku Transaksi | disembunyikan | ya (filter tanggal, barang, alasan, halaman detail) |
| Uji Akses | ya | ya |

Menu disembunyikan di UI **dan** API tetap menolak (403). Halaman **Uji Akses** membuktikannya langsung.

## Alur data

1. Karyawan login → Keycloak menerbitkan access token (JWT, berlaku 5 menit) yang memuat nama, peran, dan scope.
2. UI memanggil `POST /v1/permintaan` dengan `Authorization: Bearer <token>`. API memeriksa tanda tangan (JWKS), masa berlaku, issuer, audience, rate limit, lalu scope.
3. API menyimpan permintaan (pemohon diambil dari token) dan mencatat event di outbox dalam satu transaksi. Relay mengirim event ke RabbitMQ; Layanan Notifikasi memberi tahu petugas.
4. Petugas login, melihat permintaan di **Permintaan Masuk**, lalu menyetujui. Dalam satu transaksi: stok berkurang, status berubah, **baris buku transaksi dicatat atas nama petugas**, dan event dikirim lewat outbox.
5. Perubahan langsung terlihat di **Buku Transaksi** (dan stok baru di **Barang & Stok**).

## Skenario demo (sekitar 5 menit)

1. Buka `http://localhost:3000` → halaman login. Masuk sebagai **budi**.
2. **Ajukan Permintaan**: pilih ATK-001, jumlah 3, bagian Finance → muncul nomor permintaan. Tunjukkan bahwa menu Buku Transaksi dan Barang & Stok tidak ada.
3. **Uji Akses** (sebagai budi): klik *Buku transaksi* → **403**; *Setujui PRM-0001* → **403**; *Tanpa token* → **401**. Ini bukti API menolak walau menu disembunyikan.
4. **Keluar**, lalu masuk sebagai **gudang**. **Permintaan Masuk** → klik **Setujui**.
5. **Barang & Stok**: stok ATK-001 berkurang. Coba kurangi 99 → galat **409** tampil jelas dengan stok tersedia.
6. **Buku Transaksi**: baris pengurangan tercatat, **oleh: gudang**, nomor permintaan terisi. Coba filter tanggal; klik Detail.
7. Terminal: `./vendor/bin/sail artisan test` di `inventori-atk/` → seluruh test lulus. Jalankan relay dan consumer untuk menunjukkan event (lihat README utama).
8. Token kedaluwarsa: di **Uji Akses**, tombol *Token awal login* menampilkan `Expired token` (401) setelah lebih dari 5 menit sejak login.

Skrip bantu: `bash data-awal.sh` (isi barang awal) dan `bash demo-kilat.sh` (demo API dengan token: 401, 201, 422, 200, 409). Keduanya memakai klien `atk-skrip`.

## Pengujian

```bash
cd inventori-atk && ./vendor/bin/sail artisan test
```

| Berkas test | Yang diuji |
| --- | --- |
| `AutentikasiTest` | Tanpa token 401 (+ `WWW-Authenticate`), token kedaluwarsa, tanda tangan palsu, audience dan issuer salah, 401 lebih dulu dari 404, `/v1/saya`, rate limiting per pengguna (429 + `Retry-After`) |
| `OtorisasiPeranTest` | Karyawan boleh mengajukan, tidak boleh menyetujui/mengubah stok/membuka buku (403); karyawan hanya melihat miliknya; petugas menyetujui dan tercatat atas namanya; filter tanggal; pegawai tanpa peran 403; service account tercatat `klien:atk-skrip` |
| `BarangApiTest`, `PermintaanApiTest`, `OutboxTest` | Perilaku bisnis dan outbox (melewati pemeriksaan token) |

Test tidak membutuhkan Keycloak: token ditandatangani kunci khusus test dan alamat JWKS dipalsukan dengan `Http::fake()`.

## Kontrak

`inventori-atk/openapi.yaml` (versi 1.1.0) memuat skema keamanan OAuth 2.0 (Authorization Code dan Client Credentials), scope per operasi, respons 401/403/429, serta operasi baru
`GET /v1/saya`, `GET /v1/permintaan`, dan `GET /v1/riwayat-stok`. Periksa dengan Spectral:

```bash
cd inventori-atk
docker run --rm -v "$(pwd)":/work -w /work stoplight/spectral lint openapi.yaml
```

## Keamanan dan konfigurasi

- Kata sandi pengguna disimpan Keycloak sebagai hash. API tidak pernah melihat kata sandi, hanya token.
- Tidak ada rahasia pada kode aplikasi. Pengaturan ada di `.env` (`OIDC_ISSUER`, `OIDC_JWKS_URL`, `OIDC_AUDIENCE`, `UI_ORIGIN`).
  Kata sandi admin Keycloak, kata sandi akun uji, dan secret `atk-skrip` di `realm-atk.json` hanya untuk latihan; di sistem sungguhan dibaca dari secret manager.
- UI adalah klien **publik** (tanpa client secret) dengan PKCE. Token disimpan di `sessionStorage` dan hilang saat tab ditutup.
- JWT tidak dapat dicabut seketika: menonaktifkan akun menghentikan token baru, sedangkan token yang beredar berlaku sampai kedaluwarsa (5 menit).
- CORS membatasi origin ke `UI_ORIGIN` (`http://localhost:3000`).

## Pemecahan masalah

| Gejala | Penyebab umum | Solusi |
| --- | --- | --- |
| Semua token ditolak 401 walau baru login | `OIDC_ISSUER` tidak sama dengan claim `iss` token (mis. memakai 127.0.0.1) | Buka UI lewat `http://localhost:3000`; `sail artisan config:clear` |
| 401 dengan detail `cURL error` / `Connection refused` | Container API tidak dapat menghubungi Keycloak | `OIDC_JWKS_URL` harus memakai nama layanan `keycloak`, bukan `localhost`; cek `sail ps` |
| Halaman login Keycloak tidak muncul / `localhost:8080` kosong | Keycloak belum siap atau port 8080 terpakai | Tunggu 1 menit; `sail logs keycloak`; hentikan aplikasi lain di 8080 (mis. Swagger UI) |
| Realm `atk` tidak ada | Berkas realm tidak terbaca | `ls inventori-atk/keycloak`; `sail up -d --force-recreate keycloak`; `sail logs keycloak \| grep -i import` |
| Pull image Keycloak gagal | Tag image tidak tersedia | Isi `KEYCLOAK_IMAGE=quay.io/keycloak/keycloak:<versi>` di `.env` lalu `sail up -d` |
| UI: "Failed to fetch" / API tidak dapat dijangkau | API berjalan di port lain atau CORS | Ubah `apiBase` di `ui-atk/config.js`; pastikan `UI_ORIGIN` di `.env` sesuai alamat UI |
| UI: `Invalid parameter: redirect_uri` | UI dibuka lewat alamat selain `http://localhost:3000` | Buka persis `http://localhost:3000` |
| Karyawan tidak bisa membuka menu petugas | Memang dirancang demikian | Masuk sebagai `gudang` |
| Port 3000 terpakai | Aplikasi lain memakai port 3000 | Isi `UI_PORT=3001` di `.env`; ubah `redirectUris`/`webOrigins` di `realm-atk.json` dan `UI_ORIGIN`, lalu buat ulang Keycloak |

Mengganti `realm-atk.json` setelah Keycloak pernah jalan: Keycloak hanya mengimpor realm yang belum ada. Jalankan `./vendor/bin/sail down keycloak` lalu
`./vendor/bin/sail up -d --force-recreate keycloak` (akun dan perubahan lewat Admin Console ikut terhapus).

## Checklist Checkpoint 2

- [ ] Semua layanan (API, UI, Keycloak) berjalan di laptop demo
- [ ] Login dan logout berfungsi; password tersimpan sebagai hash (di Keycloak)
- [ ] Token dikirim UI ke API (`Authorization: Bearer`); tanpa token 401
- [ ] Dua peran: karyawan dan petugas; menu dibatasi di UI dan API menjawab 403
- [ ] UI layanan utama: ajukan permintaan (POS) dan buku transaksi dengan filter tanggal dan detail
- [ ] Permintaan dari UI tercatat di buku transaksi lewat API
- [ ] Minimal satu pesan galat tampil jelas di UI (409 stok tidak cukup, 403, token kedaluwarsa)
- [ ] Tidak ada kredensial asli di kode; pengaturan di `.env`
- [ ] Laporan singkat 1–2 halaman diunggah ke Google Classroom
