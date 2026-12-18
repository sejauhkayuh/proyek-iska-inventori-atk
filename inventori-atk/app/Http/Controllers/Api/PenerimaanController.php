<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PenerimaanResource;
use App\Models\Penerimaan;
use App\Models\PesananPembelian;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PenerimaanController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar penerimaan, terbaru dahulu. Filter: ?pesanan=PO-0001. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Penerimaan::with(['pesanan', 'items.barang'])->orderByDesc('id');

        if ($request->filled('pesanan')) {
            $query->whereHas('pesanan', fn ($w) => $w->where('nomor', (string) $request->query('pesanan')));
        }

        return PenerimaanResource::collection($query->limit(200)->get());
    }

    public function show(Penerimaan $penerimaan): PenerimaanResource
    {
        return new PenerimaanResource($penerimaan->load('pesanan', 'items.barang'));
    }

    public function store(Request $request, PesananPembelian $pesanan): JsonResponse
    {
        $data = $request->validate([
            'no_surat_jalan' => ['nullable', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        $penerimaan = $this->service->terima(
            $pesanan,
            $data['items'],
            $data['no_surat_jalan'] ?? null,
            $data['catatan'] ?? null,
            Pelaku::dari($request),
        );

        return (new PenerimaanResource($penerimaan->load('pesanan', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/penerimaan/'.$penerimaan->nomor));
    }
}
