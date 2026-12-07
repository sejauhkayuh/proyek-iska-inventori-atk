<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PermintaanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'nomor' => $this->nomor,
            // kode_barang dan jumlah (barang pertama) dipertahankan agar klien lama tetap berfungsi; daftar lengkap ada di "items".
            'kode_barang' => $this->kode_barang,
            'jumlah' => (int) $this->jumlah,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'kode_barang' => $i->kode_barang,
                'nama_barang' => $i->barang?->nama,
                'satuan' => $i->barang?->satuan,
                'jumlah' => (int) $i->jumlah,
            ])->values()->all()),
            'pemohon' => $this->pemohon,
            'bagian' => $this->bagian,
            'departemen' => $this->whenLoaded('departemen', fn () => $this->departemen ? ['id' => $this->departemen->id, 'kode' => $this->departemen->kode, 'nama' => $this->departemen->nama] : null),
            'catatan' => $this->catatan,
            'status' => $this->status,
            'disetujui_oleh' => $this->disetujui_oleh,
            'disetujui_pada' => $this->disetujui_pada?->toIso8601String(),
            'ditolak_oleh' => $this->ditolak_oleh,
            'alasan_penolakan' => $this->alasan_penolakan,
            'diserahkan_oleh' => $this->diserahkan_oleh,
            'diserahkan_pada' => $this->diserahkan_pada?->toIso8601String(),
            'dibuat_pada' => $this->created_at?->toIso8601String(),
            'diperbarui_pada' => $this->updated_at?->toIso8601String(),
        ];
    }
}
