<?php

namespace App\Support;

use App\Models\AuditLog;

/** Mencatat jejak audit. Dipanggil di dalam transaksi yang sama dengan perubahan datanya. */
class Audit
{
    public static function catat(array $pelaku, string $aksi, string $entitas, ?string $entitasId = null, ?string $keterangan = null, ?array $data = null): void
    {
        AuditLog::create([
            'pelaku' => $pelaku['oleh'] ?? 'tidak-diketahui',
            'sub' => $pelaku['sub'] ?? null,
            'klien' => $pelaku['klien'] ?? null,
            'aksi' => $aksi,
            'entitas' => $entitas,
            'entitas_id' => $entitasId,
            'keterangan' => $keterangan !== null ? mb_substr($keterangan, 0, 255) : null,
            'data' => $data,
        ]);
    }
}
