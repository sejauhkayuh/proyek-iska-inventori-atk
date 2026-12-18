<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PesananPembelianResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->relationLoaded('items')
            ? $this->items->map(fn ($i) => [
                'kode_barang' => $i->barang->kode,
                'nama' => $i->barang->nama,
                'satuan' => $i->barang->satuan,
                'jumlah_dipesan' => (int) $i->jumlah_dipesan,
                'jumlah_diterima' => (int) $i->jumlah_diterima,
                'jumlah_diretur' => (int) $i->jumlah_diretur,
                'harga_satuan' => (int) $i->harga_satuan,
                'subtotal' => (int) $i->jumlah_dipesan * (int) $i->harga_satuan,
            ])->values()
            : null;

        return [
            'nomor' => $this->nomor,
            'status' => $this->status,
            'supplier' => $this->relationLoaded('supplier')
                ? ['id' => $this->supplier->id, 'kode' => $this->supplier->kode, 'nama' => $this->supplier->nama]
                : null,
            'catatan' => $this->catatan,
            'dibuat_oleh' => $this->dibuat_oleh,
            'dibuat_pada' => $this->created_at?->toIso8601String(),
            'dipesan_oleh' => $this->dipesan_oleh,
            'dipesan_pada' => $this->dipesan_pada?->toIso8601String(),
            'dibatalkan_oleh' => $this->dibatalkan_oleh,
            'items' => $items,
            'total' => $items === null ? null : $items->sum('subtotal'),
        ];
    }
}
