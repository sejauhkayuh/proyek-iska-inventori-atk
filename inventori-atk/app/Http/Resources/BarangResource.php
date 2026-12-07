<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Representasi barang persis seperti yang dijanjikan pada openapi.yaml. */
class BarangResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $stok = (int) $this->stok;
        $minimum = (int) $this->stok_minimum;

        return [
            'kode' => $this->kode,
            'nama' => $this->nama,
            'satuan' => $this->satuan,
            'stok' => $stok,
            'stok_minimum' => $minimum,
            'status_stok' => $stok <= 0 ? 'habis' : ($stok <= $minimum ? 'menipis' : 'aman'),
            'aktif' => (bool) $this->aktif,
            'deskripsi' => $this->deskripsi,
            'kategori' => $this->whenLoaded('kategori', fn () => $this->kategori ? ['id' => $this->kategori->id, 'nama' => $this->kategori->nama] : null),
            'lokasi' => $this->whenLoaded('lokasi', fn () => $this->lokasi ? ['id' => $this->lokasi->id, 'kode' => $this->lokasi->kode, 'nama' => $this->lokasi->nama] : null),
            'diperbarui_pada' => $this->updated_at?->toIso8601String(),
        ];
    }
}
