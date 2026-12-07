<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Departemen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MembuatToken;
use Tests\TestCase;

/** Dashboard, laporan persediaan, ekspor CSV, dan audit log. */
class LaporanTest extends TestCase
{
    use MembuatToken;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKunci();

        // Stok awal 10 tanpa baris riwayat (data warisan), dan satu barang yang sudah menipis.
        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4 80 gram', 'satuan' => 'rim', 'stok' => 10, 'stok_minimum' => 5]);
        Barang::create(['kode' => 'ATK-002', 'nama' => 'Pulpen Hitam', 'satuan' => 'pcs', 'stok' => 2, 'stok_minimum' => 5]);
    }

    private function mutasiContoh(): void
    {
        $petugas = $this->tokenPetugas();
        $this->withToken($petugas)->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => -3, 'alasan' => 'barang_keluar'])->assertOk();
        $this->withToken($petugas)->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => 5, 'alasan' => 'barang_masuk'])->assertOk();
    }

    public function test_laporan_stok_menampilkan_status_dan_dapat_difilter(): void
    {
        $petugas = $this->tokenPetugas();

        $r = $this->withToken($petugas)->getJson('/api/v1/laporan/stok')->assertOk()->assertJsonCount(2, 'data');
        $baris = collect($r->json('data'))->keyBy('kode');
        $this->assertSame('aman', $baris['ATK-001']['status']);
        $this->assertSame('menipis', $baris['ATK-002']['status']);

        $this->withToken($petugas)->getJson('/api/v1/laporan/stok?hanya_menipis=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'ATK-002');
    }

    public function test_kartu_stok_menghitung_saldo_awal_dan_saldo_berjalan(): void
    {
        $this->mutasiContoh();

        $this->withToken($this->tokenPetugas())->getJson('/api/v1/laporan/kartu-stok?kode_barang=ATK-001')
            ->assertOk()
            ->assertJsonPath('meta.stok_awal', 10)
            ->assertJsonPath('meta.stok_akhir', 12)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.keluar', 3)
            ->assertJsonPath('data.0.saldo', 7)
            ->assertJsonPath('data.1.masuk', 5)
            ->assertJsonPath('data.1.saldo', 12);
    }

    public function test_kartu_stok_pada_rentang_masa_depan_kosong_dengan_saldo_sama_dengan_stok(): void
    {
        $this->mutasiContoh();

        $this->withToken($this->tokenPetugas())->getJson('/api/v1/laporan/kartu-stok?kode_barang=ATK-001&dari=2999-01-01')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.stok_awal', 12)->assertJsonPath('meta.stok_akhir', 12);
    }

    public function test_kartu_stok_membutuhkan_kode_barang_yang_ada(): void
    {
        $petugas = $this->tokenPetugas();
        $this->withToken($petugas)->getJson('/api/v1/laporan/kartu-stok')->assertStatus(422);
        $this->withToken($petugas)->getJson('/api/v1/laporan/kartu-stok?kode_barang=ATK-999')->assertNotFound();
    }

    public function test_mutasi_menghitung_stok_awal_masuk_keluar_dan_stok_akhir(): void
    {
        $this->mutasiContoh();

        $r = $this->withToken($this->tokenPetugas())->getJson('/api/v1/laporan/mutasi')->assertOk();
        $baris = collect($r->json('data'))->keyBy('kode')['ATK-001'];
        $this->assertSame(10, $baris['stok_awal']);
        $this->assertSame(5, $baris['masuk']);
        $this->assertSame(3, $baris['keluar']);
        $this->assertSame(12, $baris['stok_akhir']);
    }

    public function test_mutasi_pada_rentang_sebelum_semua_transaksi_tidak_memuat_pergerakan(): void
    {
        $this->mutasiContoh();

        $r = $this->withToken($this->tokenPetugas())->getJson('/api/v1/laporan/mutasi?sampai=2000-01-01')->assertOk();
        $baris = collect($r->json('data'))->keyBy('kode')['ATK-001'];
        $this->assertSame(10, $baris['stok_awal']);
        $this->assertSame(0, $baris['masuk']);
        $this->assertSame(0, $baris['keluar']);
        $this->assertSame(10, $baris['stok_akhir']);
    }

    public function test_pemakaian_per_departemen_hanya_menghitung_yang_sudah_diserahkan(): void
    {
        $finance = Departemen::create(['kode' => 'FIN', 'nama' => 'Finance']);

        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan', [
            'departemen_id' => $finance->id, 'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3]],
        ])->assertCreated();
        $this->withToken($this->tokenKaryawan('sari', 'Sari Wulandari'))->postJson('/api/v1/permintaan', [
            'departemen_id' => $finance->id, 'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 4]],
        ])->assertCreated();

        $this->withToken($this->tokenKepala())->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertOk();
        $this->withToken($this->tokenPetugas())->postJson('/api/v1/permintaan/PRM-0001/penyerahan', [])->assertOk();
        // PRM-0002 belum disetujui sehingga tidak dihitung.

        $this->withToken($this->tokenAuditor())->getJson('/api/v1/laporan/pemakaian-departemen')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.departemen', 'Finance')
            ->assertJsonPath('data.0.kode_barang', 'ATK-001')
            ->assertJsonPath('data.0.total', 3);
    }

    public function test_ekspor_csv_memakai_bom_dan_mencegah_csv_injection(): void
    {
        Barang::create(['kode' => 'ATK-003', 'nama' => '=HYPERLINK("http://jahat.test")', 'satuan' => 'pcs', 'stok' => 1, 'stok_minimum' => 1]);

        $r = $this->withToken($this->tokenPetugas())->get('/api/v1/laporan/stok?format=csv');
        $r->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $isi = $r->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $isi);
        $this->assertStringContainsString('Kode,Nama,Kategori', $isi);
        $this->assertStringContainsString("'=HYPERLINK", $isi);
    }

    public function test_dashboard_menghitung_ringkasan(): void
    {
        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan', [
            'bagian' => 'Finance', 'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertCreated();

        $this->withToken($this->tokenKepala())->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.ringkasan.jumlah_barang', 2)
            ->assertJsonPath('data.ringkasan.barang_menipis', 1)
            ->assertJsonPath('data.ringkasan.permintaan_diajukan', 1)
            ->assertJsonPath('data.barang_menipis.0.kode', 'ATK-002')
            ->assertJsonPath('data.permintaan_terbaru.0.nomor', 'PRM-0001');
    }

    public function test_audit_log_dapat_dibaca_auditor_dan_difilter(): void
    {
        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/permintaan', [
            'bagian' => 'Finance', 'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertCreated();

        $auditor = $this->tokenAuditor();
        $this->withToken($auditor)->getJson('/api/v1/audit-log')
            ->assertOk()->assertJsonPath('data.0.aksi', 'permintaan.diajukan')->assertJsonPath('data.0.pelaku', 'budi');

        $this->withToken($auditor)->getJson('/api/v1/audit-log?aksi=barang')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($auditor)->getJson('/api/v1/audit-log?pelaku=bud')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($auditor)->getJson('/api/v1/audit-log?dari=kemarin')->assertStatus(422);
    }

    public function test_riwayat_stok_membawa_nomor_permintaan_dan_pelaku(): void
    {
        $this->mutasiContoh();

        $this->withToken($this->tokenAuditor())->getJson('/api/v1/riwayat-stok')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.oleh', 'gudang');
    }
}
