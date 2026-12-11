<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            // unit_id is optional — omitting it means "use base unit (factor = 1)"
            'items.*.unit_id' => ['sometimes', 'nullable', 'integer', 'exists:product_units,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Penjualan harus memiliki setidaknya satu barang.',
            'items.min' => 'Penjualan harus memiliki setidaknya satu barang.',
            'items.*.product_id.exists' => 'Barang tidak ditemukan atau sudah tidak aktif.',
            'items.*.quantity.gt' => 'Kuantitas harus lebih dari nol.',
            'items.*.unit_id.exists' => 'Satuan tidak ditemukan.',
            'amount_paid.min' => 'Jumlah bayar tidak boleh negatif.',
        ];
    }

    /**
     * Cross-field checks that require both product_id and unit_id from the
     * same item index:
     *   1. unit must belong to the same product (IDOR prevention)
     *   2. unit must be active for new transactions
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach ($this->input('items', []) as $index => $item) {
                $unitId = $item['unit_id'] ?? null;
                $productId = $item['product_id'] ?? null;

                if (! $unitId || ! $productId) {
                    continue;
                }

                $unit = \DB::table('product_units')->where('id', $unitId)->first();

                if (! $unit) {
                    continue; // already caught by exists rule
                }

                if ((int) $unit->product_id !== (int) $productId) {
                    $v->errors()->add(
                        "items.{$index}.unit_id",
                        'Satuan tidak dimiliki oleh barang yang dipilih.'
                    );
                } elseif (! $unit->is_active) {
                    $v->errors()->add(
                        "items.{$index}.unit_id",
                        'Satuan sudah tidak aktif dan tidak dapat digunakan.'
                    );
                }
            }
        });
    }
}
