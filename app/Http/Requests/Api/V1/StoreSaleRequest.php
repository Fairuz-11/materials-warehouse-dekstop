<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdminKasir();
    }

    public function rules(): array
    {
        return [
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:100'],
            'amount_paid' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where('is_active', true),
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999.999', 'decimal:0,3'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Penjualan harus memiliki setidaknya satu barang.',
            'items.min' => 'Penjualan harus memiliki setidaknya satu barang.',
            'items.*.product_id.exists' => 'Barang tidak ditemukan atau sudah tidak aktif.',
            'items.*.quantity.gt' => 'Kuantitas harus lebih dari nol.',
            'amount_paid.min' => 'Jumlah bayar tidak boleh negatif.',
        ];
    }
}
