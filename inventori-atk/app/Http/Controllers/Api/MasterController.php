<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DataMasihDipakai;
use App\Http\Controllers\Controller;
use App\Models\Departemen;
use App\Models\Kategori;
use App\Models\Lokasi;
use App\Models\Supplier;
use App\Support\Audit;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * CRUD data master: kategori, departemen, lokasi, supplier. Satu controller dengan definisi per jenis;
 * hak akses ditentukan oleh route (atk:master untuk kategori/departemen/lokasi, atk:supplier untuk supplier).
 */
class MasterController extends Controller
{
    private function definisi(string $jenis, ?int $abaikanId = null): array
    {
        return match ($jenis) {
            'kategori' => [
                'model' => Kategori::class, 'urut' => 'nama', 'pakai' => [['barang', 'kategori_id']],
                'aturan' => [
                    'nama' => ['required', 'string', 'max:80', Rule::unique('kategori', 'nama')->ignore($abaikanId)],
                    'keterangan' => ['nullable', 'string', 'max:255'],
                ],
            ],
            'departemen' => [
                'model' => Departemen::class, 'urut' => 'nama', 'pakai' => [['permintaan', 'departemen_id']],
                'aturan' => [
                    'kode' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9-]+$/', Rule::unique('departemen', 'kode')->ignore($abaikanId)],
                    'nama' => ['required', 'string', 'max:80', Rule::unique('departemen', 'nama')->ignore($abaikanId)],
                ],
            ],
            'lokasi' => [
                'model' => Lokasi::class, 'urut' => 'kode', 'pakai' => [['barang', 'lokasi_id']],
                'aturan' => [
                    'kode' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('lokasi', 'kode')->ignore($abaikanId)],
                    'nama' => ['required', 'string', 'max:80'],
                    'keterangan' => ['nullable', 'string', 'max:255'],
                ],
            ],
            'supplier' => [
                'model' => Supplier::class, 'urut' => 'nama', 'pakai' => [],
                'aturan' => [
                    'kode' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('supplier', 'kode')->ignore($abaikanId)],
                    'nama' => ['required', 'string', 'max:120'],
                    'kontak' => ['nullable', 'string', 'max:80'],
                    'telepon' => ['nullable', 'string', 'max:30'],
                    'email' => ['nullable', 'email', 'max:120'],
                    'alamat' => ['nullable', 'string', 'max:500'],
                    'aktif' => ['sometimes', 'boolean'],
                ],
            ],
        };
    }

    public function index(Request $request, string $jenis): JsonResponse
    {
        $d = $this->definisi($jenis);
        $query = $d['model']::orderBy($d['urut']);

        if ($jenis === 'supplier' && $request->filled('aktif')) {
            $query->where('aktif', $request->boolean('aktif'));
        }

        return response()->json(['data' => $query->get()->map(fn ($m) => $m->toArray())->values()->all()]);
    }

    public function store(Request $request, string $jenis): JsonResponse
    {
        $d = $this->definisi($jenis);
        $data = $request->validate($d['aturan']);
        $pelaku = Pelaku::dari($request);

        $m = DB::transaction(function () use ($d, $data, $jenis, $pelaku) {
            $m = $d['model']::create($data);
            Audit::catat($pelaku, "{$jenis}.dibuat", $jenis, (string) $m->id, $data['nama'] ?? null, $data);

            return $m->refresh();
        });

        return response()->json(['data' => $m->toArray()], 201, ['Location' => url("/api/v1/{$jenis}/{$m->id}")]);
    }

    public function update(Request $request, string $id, string $jenis): JsonResponse
    {
        $id = (int) $id;
        $m = $this->definisi($jenis)['model']::findOrFail($id);
        $aturan = array_map(fn ($r) => array_merge(['sometimes'], $r), $this->definisi($jenis, $id)['aturan']);
        $data = $request->validate($aturan);
        $pelaku = Pelaku::dari($request);

        DB::transaction(function () use ($m, $data, $jenis, $pelaku, $id) {
            $sebelum = $m->only(array_keys($data));
            $m->update($data);
            Audit::catat($pelaku, "{$jenis}.diubah", $jenis, (string) $id, $m->nama ?? null, ['sebelum' => $sebelum, 'sesudah' => $data]);
        });

        return response()->json(['data' => $m->refresh()->toArray()]);
    }

    public function destroy(Request $request, string $id, string $jenis)
    {
        $id = (int) $id;
        $d = $this->definisi($jenis);
        $m = $d['model']::findOrFail($id);
        $pelaku = Pelaku::dari($request);

        foreach ($d['pakai'] as [$tabel, $kolom]) {
            if (DB::table($tabel)->where($kolom, $id)->exists()) {
                throw new DataMasihDipakai("Data {$jenis} ini masih dipakai pada {$tabel} sehingga tidak dapat dihapus. Nonaktifkan atau ubah datanya.");
            }
        }

        DB::transaction(function () use ($m, $jenis, $pelaku, $id) {
            $nama = $m->nama ?? null;
            $m->delete();
            Audit::catat($pelaku, "{$jenis}.dihapus", $jenis, (string) $id, $nama);
        });

        return response()->noContent();
    }
}
