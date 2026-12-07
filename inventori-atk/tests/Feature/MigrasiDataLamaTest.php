<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Departemen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migrasi data permintaan lama ke struktur baru: bagian -> departemen, item permintaan,
 * dan status lama "disetujui" (stok sudah berkurang) -> "diserahkan". Tidak ada data yang dihapus.
 */
class MigrasiDataLamaTest extends TestCase
{
    use RefreshDatabase;

    private function jalankanMigrasi(): void
    {
        $migrasi = require database_path('migrations/2026_12_01_000003_migrasi_data_permintaan_lama.php');
        $migrasi->up();
    }

    private function permintaanLama(string $nomor, string $status, string $bagian): void
    {
        DB::table('permintaan')->insert([
            'nomor' => $nomor, 'kode_barang' => 'ATK-001', 'jumlah' => 2, 'pemohon' => 'Budi Santoso', 'bagian' => $bagian,
            'status' => $status, 'disetujui_oleh' => $status === 'disetujui' ? 'gudang' : null,
            'created_at' => now()->subDay(), 'updated_at' => now()->subHour(),
        ]);
    }

    public function test_data_lama_dipetakan_tanpa_menghapus_apa_pun(): void
    {
        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4', 'satuan' => 'rim', 'stok' => 8, 'stok_minimum' => 5]);
        $this->permintaanLama('PRM-0001', 'disetujui', 'Finance');
        $this->permintaanLama('PRM-0002', 'diajukan', 'Finance');
        $this->permintaanLama('PRM-0003', 'diajukan', 'Produksi');

        $this->jalankanMigrasi();

        // departemen dari bagian (Finance dipakai dua kali, tetapi hanya dibuat satu kali)
        $this->assertSame(2, Departemen::count());
        $finance = Departemen::where('nama', 'Finance')->first();
        $this->assertNotNull($finance);
        $this->assertSame($finance->id, (int) DB::table('permintaan')->where('nomor', 'PRM-0002')->value('departemen_id'));

        // setiap permintaan lama punya satu item
        $this->assertSame(3, DB::table('permintaan_item')->count());
        $this->assertSame(2, (int) DB::table('permintaan_item')->where('kode_barang', 'ATK-001')->where('permintaan_id', DB::table('permintaan')->where('nomor', 'PRM-0001')->value('id'))->value('jumlah'));

        // status lama "disetujui" (stok sudah berkurang) menjadi "diserahkan"
        $lama = DB::table('permintaan')->where('nomor', 'PRM-0001')->first();
        $this->assertSame('diserahkan', $lama->status);
        $this->assertSame('gudang', $lama->diserahkan_oleh);
        $this->assertNotNull($lama->disetujui_pada);
        $this->assertNotNull($lama->diserahkan_pada);

        // yang masih diajukan tetap diajukan; tidak ada permintaan hilang
        $this->assertSame('diajukan', DB::table('permintaan')->where('nomor', 'PRM-0002')->value('status'));
        $this->assertSame(3, DB::table('permintaan')->count());
        $this->assertSame(8, (int) Barang::where('kode', 'ATK-001')->value('stok'));
    }

    public function test_migrasi_aman_dijalankan_ulang(): void
    {
        $this->permintaanLama('PRM-0001', 'disetujui', 'Finance');

        $this->jalankanMigrasi();
        $this->jalankanMigrasi();

        $this->assertSame(1, Departemen::count());
        $this->assertSame(1, DB::table('permintaan_item')->count());
        $this->assertSame('diserahkan', DB::table('permintaan')->where('nomor', 'PRM-0001')->value('status'));
    }

    public function test_migrasi_tidak_mengubah_status_disetujui_pada_alur_baru(): void
    {
        $this->permintaanLama('PRM-0001', 'diajukan', 'Finance');
        $this->jalankanMigrasi();

        // Permintaan baru yang disetujui (belum diserahkan) tidak boleh ikut berubah bila migrasi dijalankan ulang.
        DB::table('permintaan')->where('nomor', 'PRM-0001')->update(['status' => 'disetujui', 'disetujui_pada' => now()]);
        $this->jalankanMigrasi();

        $this->assertSame('disetujui', DB::table('permintaan')->where('nomor', 'PRM-0001')->value('status'));
    }
}
