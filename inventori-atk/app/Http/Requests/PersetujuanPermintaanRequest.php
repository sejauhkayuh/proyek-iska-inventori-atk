<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PersetujuanPermintaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Bila token milik pengguna yang login, penyetuju diambil dari token dan field ini diabaikan.
            'disetujui_oleh' => ['nullable', 'string', 'max:120'],
        ];
    }
}
