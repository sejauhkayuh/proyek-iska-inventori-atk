<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barang;
use App\Models\Departemen;
use App\Models\Outbox;
use App\Models\Permintaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MembuatToken;
use Tests\TestCase;

/**
 * Alur operasional lengkap dengan peran sebenarnya:
 * karyawan mengajukan -> Kepala Purchasing menyetujui -> Petugas Gudang menyerahkan barang.
 */
class AlurPermintaanTest extends TestCase
{
    use MembuatToken;
    use RefreshDatabase;

    private Departemen $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKunci();

        $this->finance = Departemen::create(['kode' => 'FIN', 'nama' => 'Finance']);
        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4 80 gram', 'satuan' => 'rim', 'stok' => 10, 'stok_minimum' => 5]);
        Barang::create(['kode' => 'ATK-002', 'nama' => 'Pulpen Hitam', 'satuan' => 'pcs', 'stok' => 4, 'stok_minimum' => 2]);
    }

    private function ajukan(string $token, array $timpa = [])
    {
        return $this->withToken($token)->postJson('/api/v1/permintaan', array_merge([
            'departemen_id' => $this->finance->id,
            'catatan' => 'Kebutuhan bulanan',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3], ['kode_barang' => 'ATK-002', 'jumlah' => 2]],
        ], $timpa));
    }

    private function stok(string $kode): int
    {
        return (int) Barang::where('kode', $kode)->value('stok');
    }

    public function test_alur_lengkap_dari_pengajuan_sampai_penyerahan(): void
    {
        $this->ajukan($this->tokenKaryawan())
            ->assertCreated()
            ->assertJsonPath('data.status', 'diajukan')
            ->assertJsonPath('data.pemohon', 'Budi Santoso')
            ->assertJsonPath('data.bagian', 'Finance')
            ->assertJsonPath('data.departemen.kode', 'FIN')
            ->assertJsonCount(2, 'data.items');

        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', ['catatan' => 'Disetujui'])
            ->assertOk()
            ->assertJsonPath('data.status', 'disetujui')
            ->assertJsonPath('data.disetujui_oleh', 'kepala');

        // Persetujuan belum mengurangi stok.
        $this->assertSame(10, $this->stok('ATK-001'));
        $this->assertSame(4, $this->stok('ATK-002'));

        $this->withToken($this->tokenPetugas())->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])
            ->assertOk()
            ->assertJsonPath('data.status', 'diserahkan')
            ->assertJsonPath('data.diserahkan_oleh', 'gudang');

        $this->assertSame(7, $this->stok('ATK-001'));
        $this->assertSame(2, $this->stok('ATK-002'));
        $this->assertDatabaseHas('riwayat_stok', ['perubahan' => -3, 'oleh' => 'gudang', 'permintaan_nomor' => 'PRM-0001']);
        $this->assertDatabaseHas('riwayat_stok', ['perubahan' => -2, 'oleh' => 'gudang', 'permintaan_nomor' => 'PRM-0001']);

        $this->assertContains('permintaan.diserahkan', Outbox::pluck('routing_key')->all());
        foreach (['permintaan.diajukan', 'permintaan.disetujui', 'permintaan.diserahkan'] as $aksi) {
            $this->assertTrue(AuditLog::where('aksi', $aksi)->exists(), "audit {$aksi} harus tercatat");
        }
        $this->assertSame('kepala', AuditLog::where('aksi', 'permintaan.disetujui')->value('pelaku'));
    }

    public function test_peran_tidak_dapat_saling_mengambil_tugas(): void
    {
        $this->ajukan($this->tokenKaryawan())->assertCreated();

        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertStatus(403);
        $this->withToken($this->tokenPetugas())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertStatus(403);
        $this->withToken($this->tokenSuperAdmin())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertStatus(403);

        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])->assertStatus(403);
        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])->assertStatus(403);

        $this->assertSame(10, $this->stok('ATK-001'));
    }

    public function test_pemohon_dapat_membatalkan_permintaannya_sendiri_selama_diajukan(): void
    {
        $this->ajukan($this->tokenKaryawan('budi', 'Budi Santoso'))->assertCreated();

        $this->withToken($this->tokenKaryawan('sari', 'Sari Wulandari'))->postJson('/api/v1/permintaan/PRM-0001/pembatalan', [])
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/tidak-berhak');

        $this->withToken($this->tokenKaryawan('budi', 'Budi Santoso'))->postJson('/api/v1/permintaan/PRM-0001/pembatalan', [])
            ->assertOk()
            ->assertJsonPath('data.status', 'dibatalkan');

        $this->withToken($this->tokenKaryawan('budi', 'Budi Santoso'))->postJson('/api/v1/permintaan/PRM-0001/pembatalan', [])->assertStatus(409);
        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertStatus(409);
        $this->assertTrue(AuditLog::where('aksi', 'permintaan.dibatalkan')->exists());
    }

    public function test_pemohon_tidak_dapat_membatalkan_permintaan_yang_sudah_disetujui(): void
    {
        $this->ajukan($this->tokenKaryawan())->assertCreated();
        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan/PRM-0001/pembatalan', [])->assertStatus(409);
    }

    public function test_penolakan_membawa_alasan_yang_terlihat_oleh_pemohon(): void
    {
        $this->ajukan($this->tokenKaryawan())->assertCreated();

        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/penolakan', [])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['alasan']]);

        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/penolakan', ['alasan' => 'Anggaran bulan ini habis'])
            ->assertOk()->assertJsonPath('data.status', 'ditolak')->assertJsonPath('data.ditolak_oleh', 'kepala');

        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/permintaan/PRM-0001')
            ->assertOk()->assertJsonPath('data.alasan_penolakan', 'Anggaran bulan ini habis');

        $this->assertContains('permintaan.ditolak', Outbox::pluck('routing_key')->all());
        $this->assertSame(10, $this->stok('ATK-001'));
    }

    public function test_kebijakan_persetujuan_otomatis_langsung_menyetujui_saat_diajukan(): void
    {
        config(['atk.persetujuan_permintaan' => 'otomatis']);

        $this->ajukan($this->tokenKaryawan())
            ->assertCreated()
            ->assertJsonPath('data.status', 'disetujui')
            ->assertJsonPath('data.disetujui_oleh', 'sistem');

        $this->assertSame(['permintaan.diajukan', 'permintaan.disetujui'], Outbox::orderBy('id')->pluck('routing_key')->all());
        $this->assertSame(10, $this->stok('ATK-001'));
    }

    public function test_barang_nonaktif_tidak_dapat_diminta(): void
    {
        Barang::where('kode', 'ATK-002')->update(['aktif' => false]);

        $this->ajukan($this->tokenKaryawan())
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['items.1.kode_barang']]);

        $this->assertSame(0, Permintaan::count());
    }

    public function test_karyawan_tidak_melihat_barang_nonaktif_di_katalog(): void
    {
        Barang::where('kode', 'ATK-002')->update(['aktif' => false]);

        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/barang?semua=1')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($this->tokenPetugas())->getJson('/api/v1/barang?semua=1')
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_karyawan_hanya_melihat_permintaan_miliknya_dan_petugas_melihat_semua(): void
    {
        $this->ajukan($this->tokenKaryawan('budi', 'Budi Santoso'))->assertCreated();
        $this->ajukan($this->tokenKaryawan('sari', 'Sari Wulandari'))->assertCreated();

        $this->withToken($this->tokenKaryawan('budi', 'Budi Santoso'))->getJson('/api/v1/permintaan')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.pemohon', 'Budi Santoso');

        $this->withToken($this->tokenPetugas())->getJson('/api/v1/permintaan')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($this->tokenAuditor())->getJson('/api/v1/permintaan')->assertOk()->assertJsonCount(2, 'data');

        $this->withToken($this->tokenKaryawan('sari', 'Sari Wulandari'))->getJson('/api/v1/permintaan/PRM-0001')
            ->assertStatus(403)->assertJsonPath('type', 'https://inventori-atk.test/problem/tidak-berhak');
    }

    public function test_daftar_permintaan_dapat_difilter_menurut_status_dan_departemen(): void
    {
        $this->ajukan($this->tokenKaryawan('budi', 'Budi Santoso'))->assertCreated();
        $this->ajukan($this->tokenKaryawan('sari', 'Sari Wulandari'), ['departemen_id' => null, 'bagian' => 'Produksi'])->assertCreated();
        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();

        $petugas = $this->tokenPetugas();
        $this->withToken($petugas)->getJson('/api/v1/permintaan?status=disetujui')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nomor', 'PRM-0001');
        $this->withToken($petugas)->getJson('/api/v1/permintaan?departemen_id='.$this->finance->id)->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($petugas)->getJson('/api/v1/permintaan?kode_barang=ATK-002')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($petugas)->getJson('/api/v1/permintaan?status=salah')->assertStatus(422);
    }
}
