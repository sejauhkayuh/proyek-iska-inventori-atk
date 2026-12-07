<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TambahBarangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kode' => ['required', 'string', 'regex:/^[A-Z]{3}-[0-9]{3}$/', 'unique:barang,kode'],
            'nama' => ['required', 'string', 'max:120'],
            'satuan' => ['required', Rule::in(config('atk.satuan'))],
            'stok_minimum' => ['required', 'integer', 'min:0'],
            'stok' => ['sometimes', 'integer', 'min:0'],
            'kategori_id' => ['nullable', 'integer', 'exists:kategori,id'],
            'lokasi_id' => ['nullable', 'integer', 'exists:lokasi,id'],
            'deskripsi' => ['nullable', 'string', 'max:255'],
        ];
    }
}
