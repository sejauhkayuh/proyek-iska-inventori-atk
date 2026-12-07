<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Satu baris buku transaksi (schema RiwayatStok di openapi.yaml). */
class RiwayatStokResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'kode_barang' => $this->kode_barang,
            'nama_barang' => $this->nama_barang,
            'perubahan' => (int) $this->perubahan,
            'alasan' => $this->alasan,
            'stok_sesudah' => (int) $this->stok_sesudah,
            'oleh' => $this->oleh,
            'klien' => $this->klien,
            'permintaan_nomor' => $this->permintaan_nomor,
            'waktu' => $this->created_at ? \Illuminate\Support\Carbon::parse($this->created_at)->toIso8601String() : null,
        ];
    }
}
