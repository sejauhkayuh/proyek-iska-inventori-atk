<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\BarangController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\LaporanController;
use App\Http\Controllers\Api\MasterController;
use App\Http\Controllers\Api\PembelianController;
use App\Http\Controllers\Api\PenerimaanController;
use App\Http\Controllers\Api\ReturSupplierController;
use App\Http\Controllers\Api\PermintaanController;
use App\Http\Controllers\Api\ProfilSayaController;
use App\Http\Controllers\Api\RiwayatStokController;
use Illuminate\Support\Facades\Route;

// Awalan /api ditambahkan otomatis oleh Laravel; /v1 adalah versi MAJOR kontrak.
// Setiap route wajib membawa access token (JWT) dari Keycloak dengan scope yang sesuai.
// Role di Keycloak diterjemahkan menjadi scope (lihat docs/peran-dan-akses.md):
//   atk:baca     membaca barang, data master dasar, dan permintaan (milik sendiri bila bukan petugas/penyetuju)
//   atk:ajukan   mengajukan dan membatalkan permintaan sendiri        (karyawan)
//   atk:setujui  menyetujui atau menolak permintaan                   (Kepala Purchasing)
//   atk:kelola   mengelola barang dan stok, menyerahkan barang        (Petugas Gudang)
//   atk:master   mengelola kategori, departemen, lokasi               (Petugas Gudang, Admin Purchasing, Super Admin)
//   atk:supplier mengelola supplier                                   (Admin Purchasing, Kepala Purchasing, Super Admin)
//   atk:laporan  dashboard, laporan, buku transaksi                   (semua selain karyawan)
//   atk:audit    audit log                                            (Auditor, Kepala Purchasing, Super Admin)
Route::prefix('v1')->group(function () {
    // Cukup token yang sah, tanpa scope tertentu.
    Route::get('/saya', ProfilSayaController::class)->middleware('jwt');

    Route::middleware('jwt:atk:baca')->group(function () {
        Route::get('/barang', [BarangController::class, 'index']);
        Route::get('/barang/{barang:kode}', [BarangController::class, 'show']);
        Route::get('/permintaan', [PermintaanController::class, 'index']);
        Route::get('/permintaan/{permintaan:nomor}', [PermintaanController::class, 'show']);
        Route::get('/kategori', [MasterController::class, 'index'])->defaults('jenis', 'kategori');
        Route::get('/departemen', [MasterController::class, 'index'])->defaults('jenis', 'departemen');
        Route::get('/lokasi', [MasterController::class, 'index'])->defaults('jenis', 'lokasi');
    });

    Route::middleware('jwt:atk:ajukan')->group(function () {
        Route::post('/permintaan', [PermintaanController::class, 'store']);
        Route::post('/permintaan/{permintaan:nomor}/pembatalan', [PermintaanController::class, 'batalkan']);
    });

    Route::middleware('jwt:atk:setujui')->group(function () {
        Route::post('/permintaan/{permintaan:nomor}/persetujuan', [PermintaanController::class, 'setujui']);
        Route::post('/permintaan/{permintaan:nomor}/penolakan', [PermintaanController::class, 'tolak']);
    });

    Route::middleware('jwt:atk:kelola')->group(function () {
        Route::post('/barang', [BarangController::class, 'store']);
        Route::put('/barang/{barang:kode}', [BarangController::class, 'update']);
        Route::post('/barang/{barang:kode}/penyesuaian-stok', [BarangController::class, 'sesuaikanStok']);
        Route::post('/permintaan/{permintaan:nomor}/penyerahan', [PermintaanController::class, 'serahkan']);
    });

    Route::middleware('jwt:atk:master')->group(function () {
        foreach (['kategori', 'departemen', 'lokasi'] as $jenis) {
            Route::post("/{$jenis}", [MasterController::class, 'store'])->defaults('jenis', $jenis);
            Route::put("/{$jenis}/{id}", [MasterController::class, 'update'])->defaults('jenis', $jenis)->whereNumber('id');
            Route::delete("/{$jenis}/{id}", [MasterController::class, 'destroy'])->defaults('jenis', $jenis)->whereNumber('id');
        }
    });

    Route::middleware('jwt:atk:supplier')->group(function () {
        Route::get('/supplier', [MasterController::class, 'index'])->defaults('jenis', 'supplier');
        Route::post('/supplier', [MasterController::class, 'store'])->defaults('jenis', 'supplier');
        Route::put('/supplier/{id}', [MasterController::class, 'update'])->defaults('jenis', 'supplier')->whereNumber('id');
        Route::delete('/supplier/{id}', [MasterController::class, 'destroy'])->defaults('jenis', 'supplier')->whereNumber('id');
    });

    Route::middleware('jwt:atk:laporan')->group(function () {
        Route::get('/dashboard', DashboardController::class);
        Route::get('/riwayat-stok', [RiwayatStokController::class, 'index']);
        Route::get('/laporan/stok', [LaporanController::class, 'stok']);
        Route::get('/laporan/kartu-stok', [LaporanController::class, 'kartuStok']);
        Route::get('/laporan/mutasi', [LaporanController::class, 'mutasi']);
        Route::get('/laporan/pemakaian-departemen', [LaporanController::class, 'pemakaianDepartemen']);
    });

    // Fase 2: pembelian, penerimaan, retur ke supplier. Memakai scope yang sudah ada (tanpa perubahan Keycloak).
    Route::middleware('jwt:atk:laporan')->group(function () {
        Route::get('/pembelian', [PembelianController::class, 'index']);
        Route::get('/pembelian/{pesanan:nomor}', [PembelianController::class, 'show']);
        Route::get('/penerimaan', [PenerimaanController::class, 'index']);
        Route::get('/penerimaan/{penerimaan:nomor}', [PenerimaanController::class, 'show']);
        Route::get('/retur', [ReturSupplierController::class, 'index']);
        Route::get('/retur/{retur:nomor}', [ReturSupplierController::class, 'show']);
        Route::get('/supplier-aktif', [PembelianController::class, 'supplierAktif']);
    });

    Route::middleware('jwt:atk:kelola')->group(function () {
        Route::post('/pembelian', [PembelianController::class, 'store']);
        Route::post('/pembelian/{pesanan:nomor}/pemesanan', [PembelianController::class, 'pesan']);
        Route::post('/pembelian/{pesanan:nomor}/pembatalan', [PembelianController::class, 'batalkan']);
        Route::post('/pembelian/{pesanan:nomor}/penerimaan', [PenerimaanController::class, 'store']);
        Route::post('/pembelian/{pesanan:nomor}/retur', [ReturSupplierController::class, 'store']);
    });

    Route::middleware('jwt:atk:audit')->group(function () {
        Route::get('/audit-log', [AuditLogController::class, 'index']);
    });
});
