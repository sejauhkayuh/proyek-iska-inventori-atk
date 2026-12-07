<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PenyesuaianStokRequest;
use App\Http\Requests\TambahBarangRequest;
use App\Http\Resources\BarangResource;
use App\Models\Barang;
use App\Services\StokService;
use App\Support\Audit;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BarangController extends Controller
{
    public function __construct(private readonly StokService $stok)
    {
    }

    /**
     * Daftar barang. Pemanggil biasa hanya melihat barang aktif; petugas gudang dan pengelola master data
     * dapat menambahkan ?semua=1 untuk menyertakan barang nonaktif.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $pelaku = Pelaku::dari($request);
        $query = Barang::with(['kategori', 'lokasi'])->orderBy('kode');

        if (! ($request->boolean('semua') && ($pelaku['boleh_kelola'] || $pelaku['boleh_master']))) {
            $query->where('aktif', true);
        }
        if ($request->filled('q')) {
            $kata = '%'.$request->query('q').'%';
            $query->where(fn ($w) => $w->where('kode', 'like', $kata)->orWhere('nama', 'like', $kata));
        }
        if ($request->filled('kategori_id')) {
            $query->where('kategori_id', (int) $request->query('kategori_id'));
        }
        if ($request->filled('lokasi_id')) {
            $query->where('lokasi_id', (int) $request->query('lokasi_id'));
        }

        return BarangResource::collection($query->get());
    }

    public function store(TambahBarangRequest $request): JsonResponse
    {
        $data = $request->validated();
        $stokAwal = (int) ($data['stok'] ?? 0);
        unset($data['stok']);
        $pelaku = Pelaku::dari($request);

        $barang = DB::transaction(function () use ($data, $stokAwal, $pelaku) {
            $b = Barang::create($data + ['stok' => 0]);

            // Stok awal dicatat sebagai barang masuk agar punya jejak di buku transaksi.
            if ($stokAwal > 0) {
                $this->stok->terapkan($b->kode, $stokAwal, 'barang_masuk', $pelaku);
            }

            Audit::catat($pelaku, 'barang.dibuat', 'barang', $b->kode, $b->nama, ['stok_awal' => $stokAwal]);

            return $b->refresh();
        });

        return (new BarangResource($barang->load('kategori', 'lokasi')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/barang/'.$barang->kode));
    }

    public function show(Barang $barang): BarangResource
    {
        return new BarangResource($barang->load('kategori', 'lokasi'));
    }

    /** Mengubah data barang (bukan stok; stok hanya berubah lewat transaksi). */
    public function update(Request $request, Barang $barang): BarangResource
    {
        $data = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:120'],
            'satuan' => ['sometimes', 'required', Rule::in(config('atk.satuan'))],
            'stok_minimum' => ['sometimes', 'required', 'integer', 'min:0'],
            'kategori_id' => ['sometimes', 'nullable', 'integer', 'exists:kategori,id'],
            'lokasi_id' => ['sometimes', 'nullable', 'integer', 'exists:lokasi,id'],
            'deskripsi' => ['sometimes', 'nullable', 'string', 'max:255'],
            'aktif' => ['sometimes', 'required', 'boolean'],
        ]);
        $pelaku = Pelaku::dari($request);

        DB::transaction(function () use ($barang, $data, $pelaku) {
            $sebelum = $barang->only(array_keys($data));
            $barang->update($data);
            Audit::catat($pelaku, 'barang.diubah', 'barang', $barang->kode, $barang->nama, ['sebelum' => $sebelum, 'sesudah' => $data]);
        });

        return new BarangResource($barang->refresh()->load('kategori', 'lokasi'));
    }

    public function sesuaikanStok(PenyesuaianStokRequest $request, Barang $barang): BarangResource
    {
        $pelaku = Pelaku::dari($request);
        $perubahan = (int) $request->input('perubahan');
        $alasan = (string) $request->input('alasan');

        $hasil = DB::transaction(function () use ($barang, $perubahan, $alasan, $pelaku) {
            $b = $this->stok->terapkan($barang->kode, $perubahan, $alasan, $pelaku);
            Audit::catat($pelaku, 'stok.disesuaikan', 'barang', $b->kode, "{$alasan}: {$perubahan}", ['stok_sesudah' => $b->stok]);

            return $b;
        });

        return new BarangResource($hasil->load('kategori', 'lokasi'));
    }
}
