<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 (aditif): pembelian, penerimaan barang, dan retur ke supplier.
 * Tidak mengubah atau menghapus tabel yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pesanan_pembelian', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('supplier_id')->constrained('supplier');
            $table->string('status', 20)->index();
            $table->string('catatan', 255)->nullable();
            $table->string('dibuat_oleh', 120);
            $table->string('dipesan_oleh', 120)->nullable();
            $table->timestamp('dipesan_pada')->nullable();
            $table->string('dibatalkan_oleh', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('pesanan_pembelian_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah_dipesan');
            $table->unsignedInteger('jumlah_diterima')->default(0);
            $table->unsignedInteger('jumlah_diretur')->default(0);
            $table->unsignedBigInteger('harga_satuan')->default(0);
            $table->unique(['pesanan_pembelian_id', 'barang_id']);
        });

        Schema::create('penerimaan', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian');
            $table->string('no_surat_jalan', 60)->nullable();
            $table->string('catatan', 255)->nullable();
            $table->string('diterima_oleh', 120);
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('penerimaan_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('penerimaan_id')->constrained('penerimaan')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah');
        });

        Schema::create('retur_supplier', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian');
            $table->string('alasan', 255);
            $table->string('dibuat_oleh', 120);
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('retur_supplier_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retur_supplier_id')->constrained('retur_supplier')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retur_supplier_item');
        Schema::dropIfExists('retur_supplier');
        Schema::dropIfExists('penerimaan_item');
        Schema::dropIfExists('penerimaan');
        Schema::dropIfExists('pesanan_pembelian_item');
        Schema::dropIfExists('pesanan_pembelian');
    }
};
