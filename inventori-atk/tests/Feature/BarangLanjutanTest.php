<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifikasiJwt;
use App\Models\AuditLog;
use App\Models\Barang;
use App\Models\Kategori;
use App\Models\Lokasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pengelolaan barang: kategori, lokasi, stok minimum, status aktif, stok awal, dan pencarian. */
class BarangLanjutanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifikasiJwt::class);
    }

    private function barang(string $kode = 'ATK-001', int $stok = 10): Barang
    {
        return Barang::create(['kode' => $kode, 'nama' => 'Barang '.$kode, 'satuan' => 'rim', 'stok' => $stok, 'stok_minimum' => 5]);
    }

    public function test_barang_dapat_diubah_tanpa_mengubah_stok(): void
    {
        $this->barang();
        $kategori = Kategori::create(['nama' => 'Kertas']);
        $lokasi = Lokasi::create(['kode' => 'GDG-A', 'nama' => 'Rak A']);

        $this->putJson('/api/v1/barang/ATK-001', [
            'nama' => 'Kertas A4 80 gram', 'stok_minimum' => 8, 'kategori_id' => $kategori->id, 'lokasi_id' => $lokasi->id, 'deskripsi' => 'Putih',
        ])
            ->assertOk()
            ->assertJsonPath('data.nama', 'Kertas A4 80 gram')
            ->assertJsonPath('data.stok_minimum', 8)
            ->assertJsonPath('data.stok', 10)
            ->assertJsonPath('data.kategori.nama', 'Kertas')
            ->assertJsonPath('data.lokasi.kode', 'GDG-A');

        $this->assertTrue(AuditLog::where('aksi', 'barang.diubah')->where('entitas_id', 'ATK-001')->exists());
    }

    public function test_ubah_barang_menolak_satuan_dan_kategori_yang_tidak_valid_serta_kode_yang_tidak_ada(): void
    {
        $this->barang();

        $this->putJson('/api/v1/barang/ATK-001', ['satuan' => 'galon'])->assertStatus(422)->assertJsonStructure(['errors' => ['satuan']]);
        $this->putJson('/api/v1/barang/ATK-001', ['kategori_id' => 999])->assertStatus(422)->assertJsonStructure(['errors' => ['kategori_id']]);
        $this->putJson('/api/v1/barang/ATK-999', ['nama' => 'X'])->assertNotFound();
    }

    public function test_barang_nonaktif_disembunyikan_kecuali_diminta(): void
    {
        $this->barang('ATK-001');
        $this->barang('ATK-002');
        $this->putJson('/api/v1/barang/ATK-002', ['aktif' => false])->assertOk()->assertJsonPath('data.aktif', false);

        $this->getJson('/api/v1/barang')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/barang?semua=1')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_stok_awal_saat_membuat_barang_tercatat_di_buku_transaksi(): void
    {
        $this->postJson('/api/v1/barang', ['kode' => 'ATK-010', 'nama' => 'Spidol', 'satuan' => 'pcs', 'stok_minimum' => 2, 'stok' => 5])
            ->assertCreated()->assertJsonPath('data.stok', 5);

        $this->assertDatabaseHas('riwayat_stok', ['perubahan' => 5, 'alasan' => 'barang_masuk', 'stok_sesudah' => 5]);
        $this->assertTrue(AuditLog::where('aksi', 'barang.dibuat')->where('entitas_id', 'ATK-010')->exists());
    }

    public function test_satuan_baru_diterima_dan_status_stok_dihitung(): void
    {
        $this->postJson('/api/v1/barang', ['kode' => 'ATK-011', 'nama' => 'Tinta', 'satuan' => 'botol', 'stok_minimum' => 3, 'stok' => 2])
            ->assertCreated()->assertJsonPath('data.status_stok', 'menipis');

        $this->postJson('/api/v1/barang', ['kode' => 'ATK-012', 'nama' => 'Klip', 'satuan' => 'box', 'stok_minimum' => 3])
            ->assertCreated()->assertJsonPath('data.status_stok', 'habis');
    }

    public function test_pencarian_dan_filter_kategori(): void
    {
        $kategori = Kategori::create(['nama' => 'Kertas']);
        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4', 'satuan' => 'rim', 'stok' => 1, 'stok_minimum' => 1, 'kategori_id' => $kategori->id]);
        Barang::create(['kode' => 'ATK-002', 'nama' => 'Pulpen Hitam', 'satuan' => 'pcs', 'stok' => 1, 'stok_minimum' => 1]);

        $this->getJson('/api/v1/barang?q=pulpen')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'ATK-002');
        $this->getJson('/api/v1/barang?kategori_id='.$kategori->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'ATK-001');
    }

    public function test_penyesuaian_stok_tercatat_di_audit_log(): void
    {
        $this->barang();

        $this->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => -2, 'alasan' => 'koreksi'])->assertOk();

        $this->assertTrue(AuditLog::where('aksi', 'stok.disesuaikan')->where('entitas_id', 'ATK-001')->exists());
    }
}
