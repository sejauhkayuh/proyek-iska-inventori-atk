<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifikasiJwt;
use App\Models\Barang;
use App\Models\Permintaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Siklus permintaan: diajukan -> disetujui -> diserahkan (stok berkurang saat diserahkan), ditolak.
 * Pemeriksaan token dilewati; autentikasi dan peran diuji di AutentikasiTest dan OtorisasiPeranTest.
 */
class PermintaanApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifikasiJwt::class);
    }

    private function barangContoh(int $stok = 10, string $kode = 'ATK-001'): Barang
    {
        return Barang::create(['kode' => $kode, 'nama' => 'Barang '.$kode, 'satuan' => 'rim', 'stok' => $stok, 'stok_minimum' => 5]);
    }

    private function ajukan(array $timpa = [])
    {
        return $this->postJson('/api/v1/permintaan', array_merge([
            'pemohon' => 'Budi Santoso', 'bagian' => 'Finance', 'kode_barang' => 'ATK-001', 'jumlah' => 3,
        ], $timpa));
    }

    private function stok(string $kode = 'ATK-001'): int
    {
        return (int) Barang::where('kode', $kode)->value('stok');
    }

    public function test_mengajukan_permintaan_mengembalikan_201_location_dan_status_diajukan(): void
    {
        $this->barangContoh();

        $this->ajukan(['jumlah' => 2])
            ->assertCreated()
            ->assertHeader('Location', url('/api/v1/permintaan/PRM-0001'))
            ->assertJsonPath('data.nomor', 'PRM-0001')
            ->assertJsonPath('data.status', 'diajukan')
            ->assertJsonPath('data.items.0.kode_barang', 'ATK-001')
            ->assertJsonPath('data.items.0.jumlah', 2);

        // Pengajuan tidak mengurangi stok.
        $this->assertSame(10, $this->stok());
    }

    public function test_mengajukan_permintaan_untuk_barang_yang_tidak_ada_mengembalikan_404(): void
    {
        $this->ajukan(['kode_barang' => 'ATK-999'])
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/barang-tidak-ditemukan');
    }

    public function test_nomor_permintaan_yang_tidak_ada_mengembalikan_404_problem_json(): void
    {
        $this->getJson('/api/v1/permintaan/PRM-9999')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 404);
    }

    public function test_persetujuan_mengubah_status_tetapi_belum_mengurangi_stok(): void
    {
        $this->barangContoh();
        $this->ajukan()->assertCreated();

        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])
            ->assertOk()
            ->assertJsonPath('data.status', 'disetujui');

        $this->assertSame(10, $this->stok());
    }

    public function test_menyetujui_dua_kali_ditolak_dengan_409(): void
    {
        $this->barangContoh();
        $this->ajukan()->assertCreated();
        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/permintaan-sudah-diproses');
    }

    public function test_penyerahan_mengurangi_stok_mengubah_status_dan_mencatat_riwayat(): void
    {
        $this->barangContoh();
        $this->ajukan(['jumlah' => 2])->assertCreated();
        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])
            ->assertOk()
            ->assertJsonPath('data.status', 'diserahkan');

        $this->assertSame(8, $this->stok());
        $this->assertDatabaseHas('riwayat_stok', ['perubahan' => -2, 'alasan' => 'barang_keluar', 'stok_sesudah' => 8, 'permintaan_nomor' => 'PRM-0001']);
    }

    public function test_penyerahan_sebelum_persetujuan_ditolak_dengan_409(): void
    {
        $this->barangContoh();
        $this->ajukan()->assertCreated();

        $this->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/permintaan-belum-disetujui');

        $this->assertSame(10, $this->stok());
    }

    public function test_penyerahan_saat_stok_kurang_ditolak_409_dan_status_tetap_disetujui(): void
    {
        $this->barangContoh(stok: 1);
        $this->ajukan(['jumlah' => 5])->assertCreated();
        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/stok-tidak-cukup')
            ->assertJsonPath('stok_tersedia', 1);

        $this->assertSame(1, $this->stok());
        $this->assertSame('disetujui', Permintaan::where('nomor', 'PRM-0001')->value('status'));
    }

    public function test_permintaan_banyak_barang_diserahkan_semua_atau_tidak_sama_sekali(): void
    {
        $this->barangContoh(10, 'ATK-001');
        $this->barangContoh(1, 'ATK-002');

        $this->postJson('/api/v1/permintaan', [
            'pemohon' => 'Budi Santoso', 'bagian' => 'Finance',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3], ['kode_barang' => 'ATK-002', 'jumlah' => 5]],
        ])->assertCreated()->assertJsonCount(2, 'data.items');

        $this->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/stok-tidak-cukup');

        // ATK-001 cukup, tetapi karena ATK-002 kurang, tidak ada stok yang berubah.
        $this->assertSame(10, $this->stok('ATK-001'));
        $this->assertSame(1, $this->stok('ATK-002'));
        $this->assertDatabaseCount('riwayat_stok', 0);
    }

    public function test_penolakan_wajib_beralasan_dan_mengakhiri_permintaan(): void
    {
        $this->barangContoh();
        $this->ajukan()->assertCreated();

        $this->postJson('/api/v1/permintaan/PRM-0001/penolakan', [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['alasan']]);

        $this->postJson('/api/v1/permintaan/PRM-0001/penolakan', ['alasan' => 'Anggaran bulan ini habis'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ditolak')
            ->assertJsonPath('data.alasan_penolakan', 'Anggaran bulan ini habis');

        $this->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])->assertStatus(409);
        $this->assertSame(10, $this->stok());
    }

    public function test_barang_yang_sama_dua_kali_dalam_satu_permintaan_ditolak_422(): void
    {
        $this->barangContoh();

        $this->postJson('/api/v1/permintaan', [
            'pemohon' => 'Budi', 'bagian' => 'Finance',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1], ['kode_barang' => 'ATK-001', 'jumlah' => 2]],
        ])->assertStatus(422);
    }
}
