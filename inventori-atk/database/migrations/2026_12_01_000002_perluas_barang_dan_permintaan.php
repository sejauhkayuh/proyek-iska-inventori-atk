<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 (aditif): kolom baru pada barang dan permintaan, serta tabel item permintaan.
 * Seluruh kolom lama dipertahankan dan semua kolom baru boleh kosong, sehingga data lama tetap utuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barang', function (Blueprint $table) {
            $table->unsignedBigInteger('kategori_id')->nullable()->index();
            $table->unsignedBigInteger('lokasi_id')->nullable()->index();
            $table->boolean('aktif')->default(true);
            $table->string('deskripsi', 255)->nullable();
        });

        Schema::table('permintaan', function (Blueprint $table) {
            $table->unsignedBigInteger('departemen_id')->nullable()->index();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('disetujui_pada')->nullable();
            $table->string('ditolak_oleh', 120)->nullable();
            $table->string('alasan_penolakan', 255)->nullable();
            $table->string('diserahkan_oleh', 120)->nullable();
            $table->timestamp('diserahkan_pada')->nullable();
        });

        Schema::create('permintaan_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('permintaan_id')->index();
            $table->string('kode_barang', 7)->index();
            $table->unsignedInteger('jumlah');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permintaan_item');

        Schema::table('permintaan', function (Blueprint $table) {
            $table->dropIndex(['departemen_id']);
            $table->dropColumn(['departemen_id', 'catatan', 'disetujui_pada', 'ditolak_oleh', 'alasan_penolakan', 'diserahkan_oleh', 'diserahkan_pada']);
        });

        Schema::table('barang', function (Blueprint $table) {
            $table->dropIndex(['kategori_id']);
            $table->dropIndex(['lokasi_id']);
            $table->dropColumn(['kategori_id', 'lokasi_id', 'aktif', 'deskripsi']);
        });
    }
};
