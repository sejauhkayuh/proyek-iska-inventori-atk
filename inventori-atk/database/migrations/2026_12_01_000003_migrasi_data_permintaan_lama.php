<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 1: memindahkan data permintaan lama ke struktur baru TANPA menghapus apa pun.
 *
 * 1. Setiap nilai "bagian" pada permintaan lama dijadikan data departemen, lalu permintaan dihubungkan ke sana.
 * 2. Setiap permintaan lama (satu barang) dibuatkan satu baris item permintaan.
 * 3. Status lama "disetujui" berarti persetujuan dan pengeluaran barang terjadi sekaligus (stok sudah dikurangi),
 *    sehingga dipetakan ke status baru "diserahkan". Status "disetujui" pada alur baru berarti disetujui
 *    tetapi barang belum diserahkan.
 *
 * Aman dijalankan ulang: langkah yang sudah dikerjakan dilewati.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. departemen dari kolom bagian
        $daftarBagian = DB::table('permintaan')->whereNotNull('bagian')->distinct()->pluck('bagian');
        foreach ($daftarBagian as $nama) {
            $nama = trim((string) $nama);
            if ($nama === '') {
                continue;
            }

            $id = DB::table('departemen')->where('nama', $nama)->value('id');
            if (! $id) {
                $dasar = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $nama), 0, 8)) ?: 'DEP';
                $kode = $dasar;
                $urut = 1;
                while (DB::table('departemen')->where('kode', $kode)->exists()) {
                    $kode = $dasar.$urut++;
                }
                $id = DB::table('departemen')->insertGetId([
                    'kode' => $kode, 'nama' => $nama, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('permintaan')->where('bagian', $nama)->whereNull('departemen_id')->update(['departemen_id' => $id]);
        }

        // 2. item dari kolom kode_barang dan jumlah
        DB::table('permintaan')->orderBy('id')->each(function ($p) {
            if (! DB::table('permintaan_item')->where('permintaan_id', $p->id)->exists()) {
                DB::table('permintaan_item')->insert([
                    'permintaan_id' => $p->id, 'kode_barang' => $p->kode_barang, 'jumlah' => $p->jumlah,
                ]);
            }
        });

        // 3. status lama "disetujui" (stok sudah berkurang) menjadi "diserahkan"
        DB::table('permintaan')->where('status', 'disetujui')->whereNull('disetujui_pada')->update([
            'status' => 'diserahkan',
            'disetujui_pada' => DB::raw('updated_at'),
            'diserahkan_oleh' => DB::raw('disetujui_oleh'),
            'diserahkan_pada' => DB::raw('updated_at'),
        ]);
    }

    public function down(): void
    {
        // Sengaja kosong: data hasil migrasi tidak dibongkar kembali.
    }
};
