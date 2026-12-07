<?php

namespace App\Support;

use Illuminate\Http\Response;

/** Respons CSV (UTF-8 dengan BOM agar terbaca benar di Excel). */
class Csv
{
    /**
     * @param array<string,string> $kolom kunci => judul kolom
     * @param array<int,array<string,mixed>> $baris
     */
    public static function respons(string $namaBerkas, array $kolom, array $baris): Response
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, array_values($kolom), ',', '"', '\\');

        foreach ($baris as $b) {
            $isi = [];
            foreach (array_keys($kolom) as $k) {
                $isi[] = self::aman($b[$k] ?? '');
            }
            fputcsv($h, $isi, ',', '"', '\\');
        }

        rewind($h);
        $teks = stream_get_contents($h);
        fclose($h);

        return response($teks, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$namaBerkas.'"',
        ]);
    }

    /** Mencegah CSV injection: sel teks yang diawali = + - @ diberi tanda petik. */
    private static function aman(mixed $nilai): mixed
    {
        if (is_string($nilai) && preg_match('/^[=+\-@]/', $nilai)) {
            return "'".$nilai;
        }

        return $nilai;
    }
}
