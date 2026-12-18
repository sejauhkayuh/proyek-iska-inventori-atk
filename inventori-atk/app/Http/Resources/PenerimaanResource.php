<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PenerimaanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'nomor' => $this->nomor,
            'pesanan' => $this->relationLoaded('pesanan') ? $this->pesanan->nomor : null,
            'no_surat_jalan' => $this->no_surat_jalan,
            'catatan' => $this->catatan,
            'diterima_oleh' => $this->diterima_oleh,
            'diterima_pada' => $this->created_at?->toIso8601String(),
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
