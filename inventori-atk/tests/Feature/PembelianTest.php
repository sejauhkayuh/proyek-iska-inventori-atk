<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifikasiJwt;
use App\Models\Barang;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fase 2: pembelian -> penerimaan -> retur.
 * Autentikasi dilewati (pemanggil dianggap boleh semuanya, lihat App\Support\Pelaku).
 */
class PembelianTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifikasiJwt::class);

        $this->supplier = Supplier::create(['kode' => 'SUP-001', 'nama' => 'CV Maju Jaya', 'aktif' => true]);
        Barang::create([
            'kode' => 'ATK-001', 'nama' => 'Pulpen', 'satuan' => config('atk.satuan')[0] ?? 'pcs',
            'stok' => 0, 'stok_minimum' => 5, 'aktif' => true,
        ]);
    }

    private function buatPesanan(int $jumlah = 10): string
    {
        $res = $this->postJson('/api/v1/pembelian', [
            'supplier_id' => $this->supplier->id,
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => $jumlah, 'harga_satuan' => 2500]],
        ]);
        $res->assertCreated()->assertJsonPath('data.status', 'draf')->assertJsonPath('data.total', $jumlah * 2500);

        return $res->json('data.nomor');
    }

    private function pesan(string $nomor): void
    {
        $this->postJson("/api/v1/pembelian/{$nomor}/pemesanan")->assertOk()->assertJsonPath('data.status', 'dipesan');
    }

    private function stok(): int
    {
        return (int) Barang::where('kode', 'ATK-001')->value('stok');
    }

    public function test_alur_lengkap_penerimaan_sebagian_lalu_selesai_menambah_stok(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'no_surat_jalan' => 'SJ-123',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 6]],
        ])->assertCreated()->assertJsonPath('data.pesanan', $nomor);

        $this->assertSame(6, $this->stok());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.status', 'diterima_sebagian');

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 4]],
        ])->assertCreated();

        $this->assertSame(10, $this->stok());
        $this->getJson("/api/v1/pembelian/{$nomor}")
            ->assertJsonPath('data.status', 'selesai')
            ->assertJsonPath('data.items.0.jumlah_diterima', 10);

        $this->assertSame(2, DB::table('riwayat_stok')->where('alasan', 'barang_masuk')->count());
        $this->assertSame(1, DB::table('outbox')->where('routing_key', 'pembelian.dipesan')->count());
        $this->assertSame(2, DB::table('outbox')->where('routing_key', 'pembelian.diterima')->count());
        $this->assertSame(2, DB::table('audit_log')->where('aksi', 'penerimaan.dibuat')->count());
        $this->getJson('/api/v1/penerimaan?pesanan='.$nomor)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_penerimaan_tidak_boleh_melebihi_sisa_pesanan(): void
    {
        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 6]],
        ])->assertStatus(422);

        $this->assertSame(0, $this->stok());
        $this->assertSame(0, DB::table('penerimaan')->count());
    }

    public function test_penerimaan_sebelum_dipesan_ditolak_dengan_409(): void
    {
        $nomor = $this->buatPesanan(5);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(409);

        $this->assertSame(0, $this->stok());
    }

    public function test_pesanan_draf_dan_dipesan_dapat_dibatalkan_tetapi_tidak_setelah_ada_penerimaan(): void
    {
        $draf = $this->buatPesanan(5);
        $this->postJson("/api/v1/pembelian/{$draf}/pembatalan")->assertOk()->assertJsonPath('data.status', 'dibatalkan');

        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 2]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/pembatalan")->assertStatus(409);
    }

    public function test_retur_mengurangi_stok_dan_tercatat_di_buku_transaksi_dan_audit(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 10]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Barang rusak',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3]],
        ])->assertCreated()->assertJsonPath('data.pesanan', $nomor);

        $this->assertSame(7, $this->stok());
        $this->assertSame(1, DB::table('riwayat_stok')->where('alasan', 'retur_supplier')->where('perubahan', -3)->count());
        $this->assertSame(1, DB::table('outbox')->where('routing_key', 'retur.dibuat')->count());
        $this->assertSame(1, DB::table('audit_log')->where('aksi', 'retur.dibuat')->count());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.items.0.jumlah_diretur', 3);
    }

    public function test_retur_tidak_boleh_melebihi_barang_yang_diterima(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 4]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Salah kirim',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 5]],
        ])->assertStatus(422);

        $this->assertSame(4, $this->stok());
    }

    public function test_retur_gagal_bila_stok_sudah_terpakai_dan_tidak_mengubah_apa_pun(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 10]],
        ])->assertCreated();

        // 9 unit sudah keluar (mis. diserahkan ke departemen), tersisa 1.
        $this->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => -9, 'alasan' => 'barang_keluar'])->assertOk();

        $res = $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Barang rusak',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3]],
        ]);
        $res->assertClientError();

        $this->assertSame(1, $this->stok());
        $this->assertSame(0, DB::table('retur_supplier')->count());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.items.0.jumlah_diretur', 0);
    }

    public function test_retur_sebelum_ada_penerimaan_ditolak_dengan_409(): void
    {
        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Tes',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(409);
    }

    public function test_supplier_nonaktif_tidak_dapat_dipakai_membuat_pesanan(): void
    {
        DB::table('supplier')->where('id', $this->supplier->id)->update(['aktif' => false]);

        $this->postJson('/api/v1/pembelian', [
            'supplier_id' => $this->supplier->id,
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(422);
    }

    public function test_daftar_supplier_aktif_hanya_memuat_supplier_aktif(): void
    {
        Supplier::create(['kode' => 'SUP-002', 'nama' => 'PT Nonaktif', 'aktif' => true]);
        DB::table('supplier')->where('kode', 'SUP-002')->update(['aktif' => false]);

        $this->getJson('/api/v1/supplier-aktif')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kode', 'SUP-001');
    }
}
