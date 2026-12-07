<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkpoint 2: mencatat siapa pelaku tiap kejadian.
 * - permintaan: username dan sub (id pengguna di Keycloak) pemohon, agar karyawan hanya melihat miliknya.
 * - riwayat_stok: pelaku perubahan stok (oleh, sub, klien) dan nomor permintaan asalnya (buku transaksi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permintaan', function (Blueprint $table) {
            $table->string('pemohon_username', 120)->nullable()->index();
            $table->string('pemohon_sub', 64)->nullable();
        });

        Schema::table('riwayat_stok', function (Blueprint $table) {
            $table->string('oleh', 120)->default('tidak-diketahui');
            $table->string('sub', 64)->nullable();
            $table->string('klien', 60)->nullable();
            $table->string('permintaan_nomor', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('riwayat_stok', function (Blueprint $table) {
            $table->dropColumn(['oleh', 'sub', 'klien', 'permintaan_nomor']);
        });

        Schema::table('permintaan', function (Blueprint $table) {
            $table->dropIndex(['pemohon_username']);
            $table->dropColumn(['pemohon_username', 'pemohon_sub']);
        });
    }
};
