<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RiwayatStokResource;
use App\Models\RiwayatStok;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Buku transaksi: seluruh perubahan stok beserta pelakunya (khusus petugas, scope atk:kelola). */
class RiwayatStokController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'kode_barang' => ['nullable', 'string', 'max:7'],
            'alasan' => ['nullable', 'in:barang_masuk,barang_keluar,koreksi'],
        ]);

        $query = RiwayatStok::query()
            ->join('barang', 'barang.id', '=', 'riwayat_stok.barang_id')
            ->select('riwayat_stok.*', 'barang.kode as kode_barang', 'barang.nama as nama_barang')
            ->orderByDesc('riwayat_stok.id')
            ->limit(200);

        if ($request->filled('dari')) {
            $query->whereDate('riwayat_stok.created_at', '>=', $request->query('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('riwayat_stok.created_at', '<=', $request->query('sampai'));
        }
        if ($request->filled('kode_barang')) {
            $query->where('barang.kode', $request->query('kode_barang'));
        }
        if ($request->filled('alasan')) {
            $query->where('riwayat_stok.alasan', $request->query('alasan'));
        }

        return RiwayatStokResource::collection($query->get());
    }
}
