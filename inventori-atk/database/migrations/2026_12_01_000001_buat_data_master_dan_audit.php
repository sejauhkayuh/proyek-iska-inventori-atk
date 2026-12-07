<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 (aditif): tabel master data dan audit log. Tidak mengubah atau menghapus tabel yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kategori', function (Blueprint $table) {
            $table->id();
            $table->string('nama', 80)->unique();
            $table->string('keterangan', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('departemen', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 10)->unique();
            $table->string('nama', 80)->unique();
            $table->timestamps();
        });

        Schema::create('lokasi', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama', 80);
            $table->string('keterangan', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('supplier', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama', 120);
            $table->string('kontak', 80)->nullable();
            $table->string('telepon', 30)->nullable();
            $table->string('email', 120)->nullable();
            $table->text('alamat')->nullable();
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->string('pelaku', 120);
            $table->string('sub', 64)->nullable();
            $table->string('klien', 60)->nullable();
            $table->string('aksi', 60)->index();
            $table->string('entitas', 40)->index();
            $table->string('entitas_id', 64)->nullable();
            $table->string('keterangan', 255)->nullable();
            $table->json('data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('supplier');
        Schema::dropIfExists('lokasi');
        Schema::dropIfExists('departemen');
        Schema::dropIfExists('kategori');
    }
};
