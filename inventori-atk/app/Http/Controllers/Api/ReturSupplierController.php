<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReturSupplierResource;
use App\Models\PesananPembelian;
use App\Models\ReturSupplier;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReturSupplierController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar retur ke supplier, terbaru dahulu. Filter: ?pesanan=PO-0001. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = ReturSupplier::with(['pesanan', 'items.barang'])->orderByDesc('id');

        if ($request->filled('pesanan')) {
            $query->whereHas('pesanan', fn ($w) => $w->where('nomor', (string) $request->query('pesanan')));
        }

        return ReturSupplierResource::collection($query->limit(200)->get());
    }

    public function show(ReturSupplier $retur): ReturSupplierResource
    {
        return new ReturSupplierResource($retur->load('pesanan', 'items.barang'));
    }

    public function store(Request $request, PesananPembelian $pesanan): JsonResponse
    {
        $data = $request->validate([
            'alasan' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        $retur = $this->service->retur($pesanan, $data['items'], $data['alasan'], Pelaku::dari($request));

        return (new ReturSupplierResource($retur->load('pesanan', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/retur/'.$retur->nomor));
    }
}
