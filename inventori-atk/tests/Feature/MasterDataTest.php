<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Barang;
use App\Models\Kategori;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MembuatToken;
use Tests\TestCase;

/** Data master: kategori, departemen, lokasi, supplier. */
class MasterDataTest extends TestCase
{
    use MembuatToken;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKunci();
    }

    public function test_karyawan_boleh_membaca_departemen_tetapi_tidak_boleh_mengubahnya(): void
    {
        $this->withToken($this->tokenPurchasing())->postJson('/api/v1/departemen', ['kode' => 'FIN', 'nama' => 'Finance'])->assertCreated();

        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/departemen')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kode', 'FIN');

        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/departemen', ['kode' => 'HRD', 'nama' => 'HRD'])->assertStatus(403);
    }

    public function test_kategori_dibuat_diubah_dan_tercatat_di_audit(): void
    {
        $purchasing = $this->tokenPurchasing();

        $this->withToken($purchasing)->postJson('/api/v1/kategori', ['nama' => 'Alat Tulis', 'keterangan' => 'Pulpen dan sejenisnya'])
            ->assertCreated()
            ->assertHeader('Location')
            ->assertJsonPath('data.nama', 'Alat Tulis');

        $id = Kategori::where('nama', 'Alat Tulis')->value('id');

        $this->withToken($purchasing)->putJson("/api/v1/kategori/{$id}", ['nama' => 'Alat Tulis Kantor'])
            ->assertOk()->assertJsonPath('data.nama', 'Alat Tulis Kantor');

        $this->assertTrue(AuditLog::where('aksi', 'kategori.dibuat')->where('pelaku', 'purchasing')->exists());
        $this->assertTrue(AuditLog::where('aksi', 'kategori.diubah')->exists());
    }

    public function test_nama_kategori_harus_unik(): void
    {
        $purchasing = $this->tokenPurchasing();
        $this->withToken($purchasing)->postJson('/api/v1/kategori', ['nama' => 'Kertas'])->assertCreated();

        $this->withToken($purchasing)->postJson('/api/v1/kategori', ['nama' => 'Kertas'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['nama']]);
    }

    public function test_kode_departemen_hanya_huruf_besar_angka_dan_tanda_hubung(): void
    {
        $this->withToken($this->tokenPurchasing())->postJson('/api/v1/departemen', ['kode' => 'fin', 'nama' => 'Finance'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['kode']]);
    }

    public function test_data_master_yang_masih_dipakai_tidak_boleh_dihapus(): void
    {
        $purchasing = $this->tokenPurchasing();
        $this->withToken($purchasing)->postJson('/api/v1/kategori', ['nama' => 'Kertas'])->assertCreated();
        $this->withToken($purchasing)->postJson('/api/v1/kategori', ['nama' => 'Tidak dipakai'])->assertCreated();

        $dipakai = Kategori::where('nama', 'Kertas')->value('id');
        $bebas = Kategori::where('nama', 'Tidak dipakai')->value('id');
        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4', 'satuan' => 'rim', 'stok' => 1, 'stok_minimum' => 1, 'kategori_id' => $dipakai]);

        $this->withToken($purchasing)->deleteJson("/api/v1/kategori/{$dipakai}")
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/data-masih-dipakai');
        $this->assertDatabaseHas('kategori', ['id' => $dipakai]);

        $this->withToken($purchasing)->deleteJson("/api/v1/kategori/{$bebas}")->assertNoContent();
        $this->assertDatabaseMissing('kategori', ['id' => $bebas]);
        $this->assertTrue(AuditLog::where('aksi', 'kategori.dihapus')->exists());
    }

    public function test_id_yang_tidak_ada_dijawab_404(): void
    {
        $this->withToken($this->tokenPurchasing())->putJson('/api/v1/kategori/9999', ['nama' => 'X'])
            ->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_petugas_gudang_boleh_mengelola_lokasi(): void
    {
        $this->withToken($this->tokenPetugas())->postJson('/api/v1/lokasi', ['kode' => 'GDG-A', 'nama' => 'Gudang ATK - Rak A'])
            ->assertCreated()->assertJsonPath('data.kode', 'GDG-A');
    }

    public function test_supplier_hanya_untuk_purchasing_dan_kepala(): void
    {
        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/supplier')->assertStatus(403);
        $this->withToken($this->tokenPetugas())->getJson('/api/v1/supplier')->assertStatus(403);

        $this->withToken($this->tokenPurchasing())->postJson('/api/v1/supplier', [
            'kode' => 'SUP-001', 'nama' => 'PT Kertas Nusantara', 'kontak' => 'Rina', 'telepon' => '081234567890', 'email' => 'penjualan@kertas.test',
        ])->assertCreated()->assertJsonPath('data.aktif', true);

        $this->withToken($this->tokenKepala())->getJson('/api/v1/supplier')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_email_supplier_harus_valid_dan_supplier_dapat_dinonaktifkan(): void
    {
        $purchasing = $this->tokenPurchasing();

        $this->withToken($purchasing)->postJson('/api/v1/supplier', ['kode' => 'SUP-001', 'nama' => 'PT A', 'email' => 'bukan-email'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);

        $this->withToken($purchasing)->postJson('/api/v1/supplier', ['kode' => 'SUP-001', 'nama' => 'PT A'])->assertCreated();
        $id = \App\Models\Supplier::where('kode', 'SUP-001')->value('id');

        $this->withToken($purchasing)->putJson("/api/v1/supplier/{$id}", ['aktif' => false])->assertOk()->assertJsonPath('data.aktif', false);
        $this->withToken($purchasing)->getJson('/api/v1/supplier?aktif=1')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($purchasing)->getJson('/api/v1/supplier')->assertOk()->assertJsonCount(1, 'data');
    }
}
