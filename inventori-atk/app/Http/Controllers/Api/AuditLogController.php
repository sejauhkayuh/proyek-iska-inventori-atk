<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Jejak audit seluruh aktivitas penting (khusus auditor, penyetuju, dan administrator). */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'aksi' => ['nullable', 'string', 'max:60'],
            'entitas' => ['nullable', 'string', 'max:40'],
            'pelaku' => ['nullable', 'string', 'max:120'],
        ]);

        $query = AuditLog::query()->orderByDesc('id')->limit(200);

        if ($request->filled('dari')) {
            $query->whereDate('created_at', '>=', $request->query('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('created_at', '<=', $request->query('sampai'));
        }
        if ($request->filled('aksi')) {
            $query->where('aksi', 'like', $request->query('aksi').'%');
        }
        if ($request->filled('entitas')) {
            $query->where('entitas', $request->query('entitas'));
        }
        if ($request->filled('pelaku')) {
            $query->where('pelaku', 'like', '%'.$request->query('pelaku').'%');
        }

        return response()->json(['data' => $query->get()->map(fn ($a) => [
            'waktu' => Carbon::parse($a->created_at)->toIso8601String(),
            'pelaku' => $a->pelaku,
            'klien' => $a->klien,
            'aksi' => $a->aksi,
            'entitas' => $a->entitas,
            'entitas_id' => $a->entitas_id,
            'keterangan' => $a->keterangan,
            'data' => $a->data,
        ])->values()->all()]);
    }
}
