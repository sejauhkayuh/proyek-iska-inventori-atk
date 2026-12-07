<?php

namespace App\Notifikasi;

use App\Models\LogNotifikasi;
use InvalidArgumentException;

/**
 * Handler idempoten: pesan dengan message_id yang sama hanya dicatat satu kali,
 * sehingga pengiriman ulang (at-least-once) dari outbox relay tidak menggandakan notifikasi.
 * Notifikasi disimulasikan dengan mencatatnya ke tabel log_notifikasi.
 *
 * Event permintaan: diajukan -> disetujui -> diserahkan, atau ditolak.
 */
class PenangananNotifikasi
{
    private const WAJIB = [
        'permintaan.diajukan' => ['nomor', 'kode_barang', 'jumlah', 'pemohon', 'bagian'],
        'permintaan.disetujui' => ['nomor', 'kode_barang', 'jumlah', 'pemohon', 'disetujui_oleh'],
        'permintaan.diserahkan' => ['nomor', 'pemohon', 'diserahkan_oleh'],
        'permintaan.ditolak' => ['nomor', 'pemohon', 'ditolak_oleh', 'alasan'],
    ];

    private const WAJIB_STOK = ['kode', 'perubahan', 'alasan', 'stok_sesudah', 'stok_minimum'];

    /**
     * @return bool true bila notifikasi baru dicatat, false bila duplikat
     *
     * @throws InvalidArgumentException bila pesan tidak valid (akan masuk DLQ)
     */
    public function tangani(?string $messageId, string $routingKey, array $payload): bool
    {
        if ($messageId === null || $messageId === '') {
            throw new InvalidArgumentException('message_id wajib ada');
        }

        $wajib = str_starts_with($routingKey, 'stok.')
            ? self::WAJIB_STOK
            : (self::WAJIB[$routingKey] ?? throw new InvalidArgumentException("Routing key tidak dikenal: {$routingKey}"));

        foreach ($wajib as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
                throw new InvalidArgumentException("Field wajib tidak ada: {$field}");
            }
        }

        [$jenis, $penerima, $isi] = $this->susun($routingKey, $payload);

        $log = LogNotifikasi::firstOrCreate(
            ['message_id' => $messageId],
            ['jenis' => $jenis, 'penerima' => $penerima, 'isi' => $isi, 'dikirim_pada' => now()],
        );

        return $log->wasRecentlyCreated;
    }

    private function susun(string $routingKey, array $p): array
    {
        $ringkasan = $this->ringkasanBarang($p);

        if ($routingKey === 'permintaan.diajukan') {
            return [
                'permintaan-baru',
                'kepala-purchasing',
                "Permintaan baru {$p['nomor']}: {$p['pemohon']} ({$p['bagian']}) meminta {$ringkasan}. Menunggu persetujuan.",
            ];
        }

        if ($routingKey === 'permintaan.disetujui') {
            return [
                'permintaan-disetujui',
                'petugas-gudang',
                "Permintaan {$p['nomor']} dari {$p['pemohon']} ({$ringkasan}) disetujui oleh {$p['disetujui_oleh']}. Siap diserahkan.",
            ];
        }

        if ($routingKey === 'permintaan.diserahkan') {
            return [
                'permintaan-diserahkan',
                (string) $p['pemohon'],
                "Permintaan {$p['nomor']} sudah diserahkan oleh {$p['diserahkan_oleh']}. Silakan ambil barang Anda.",
            ];
        }

        if ($routingKey === 'permintaan.ditolak') {
            return [
                'permintaan-ditolak',
                (string) $p['pemohon'],
                "Permintaan {$p['nomor']} ditolak oleh {$p['ditolak_oleh']}. Alasan: {$p['alasan']}.",
            ];
        }

        if ((int) $p['stok_sesudah'] <= (int) $p['stok_minimum']) {
            return [
                'stok-menipis',
                'purchasing',
                "Stok {$p['kode']} menipis: tersisa {$p['stok_sesudah']} (minimum {$p['stok_minimum']}).",
            ];
        }

        return [
            'info-stok',
            'purchasing',
            "Stok {$p['kode']} berubah {$p['perubahan']} ({$p['alasan']}), kini {$p['stok_sesudah']}.",
        ];
    }

    /** "3 x ATK-001, 2 x ATK-002" dari daftar items; bila tidak ada, dari barang pertama. */
    private function ringkasanBarang(array $p): string
    {
        $items = $p['items'] ?? null;
        if (is_array($items) && $items !== []) {
            return implode(', ', array_map(fn ($i) => ($i['jumlah'] ?? '?').' x '.($i['kode_barang'] ?? '?'), $items));
        }

        return isset($p['jumlah'], $p['kode_barang']) ? "{$p['jumlah']} x {$p['kode_barang']}" : '(rincian tidak tersedia)';
    }
}
