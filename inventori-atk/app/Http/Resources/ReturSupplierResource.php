<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReturSupplierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'nomor' => $this->nomor,
            'pesanan' => $this->relationLoaded('pesanan') ? $this->pesanan->nomor : null,
            'alasan' => $this->alasan,
            'dibuat_oleh' => $this->dibuat_oleh,
            'dibuat_pada' => $this->created_at?->toIso8601String(),
            'items' => $this->relationLoaded('items')
                ? $this->items->map(fn ($i) => [
                    'kode_barang' => $i->barang->kode,
                    'nama' => $i->barang->nama,
                    'satuan' => $i->barang->satuan,
                    'jumlah' => (int) $i->jumlah,
                ])->values()
                : null,
        ];
    }
}
