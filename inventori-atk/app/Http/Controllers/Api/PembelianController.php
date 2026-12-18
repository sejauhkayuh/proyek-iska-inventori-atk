<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PesananPembelianResource;
use App\Models\PesananPembelian;
use App\Models\Supplier;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PembelianController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar pesanan pembelian, terbaru dahulu. Filter: ?status= dan ?supplier_id=. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = PesananPembelian::with(['supplier', 'items.barang'])->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->query('supplier_id'));
        }

        return PesananPembelianResource::collection($query->limit(200)->get());
    }

    public function show(PesananPembelian $pesanan): PesananPembelianResource
    {
        return new PesananPembelianResource($pesanan->load('supplier', 'items.barang'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:supplier,id'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct', 'exists:barang,kode'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
            'items.*.harga_satuan' => ['nullable', 'integer', 'min:0'],
        ]);

        $pesanan = $this->service->buat((int) $data['supplier_id'], $data['items'], $data['catatan'] ?? null, Pelaku::dari($request));

        return (new PesananPembelianResource($pesanan->load('supplier', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/pembelian/'.$pesanan->nomor));
    }

    public function pesan(Request $request, PesananPembelian $pesanan): PesananPembelianResource
    {
        $hasil = $this->service->pesan($pesanan, Pelaku::dari($request));

        return new PesananPembelianResource($hasil->load('supplier', 'items.barang'));
    }

    public function batalkan(Request $request, PesananPembelian $pesanan): PesananPembelianResource
    {
        $hasil = $this->service->batalkan($pesanan, Pelaku::dari($request));

        return new PesananPembelianResource($hasil->load('supplier', 'items.barang'));
    }

    /** Supplier aktif untuk pilihan di formulir pesanan (tidak memerlukan scope atk:supplier). */
    public function supplierAktif(): JsonResponse
    {
        return response()->json([
            'data' => Supplier::where('aktif', true)->orderBy('nama')->get(['id', 'kode', 'nama']),
        ]);
    }
}
