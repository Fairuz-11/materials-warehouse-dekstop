<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a stock correction request.
 *
 * Key differences from StoreStockInRequest / StoreStockOutRequest:
 *
 *   1. reason is REQUIRED — every correction must explain why it was made.
 *   2. items.*.quantity is SIGNED:
 *        positive  → add stock  (e.g. 5.000  = found 5 extra units)
 *        negative  → remove stock  (e.g. -3.000 = 3 units missing)
 *        zero is rejected — a correction must actually change something.
 *   3. The correction is immediately confirmed; no draft state exists.
 *   4. idempotency_key is optional but recommended for safe retries.
 */
class StoreStockCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdminGudang();
    }

    public function rules(): array
    {
        return [
            'transaction_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'idempotency_key' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                // uniqueness is checked in StockService (inside the DB transaction)
                // to avoid a TOCTOU race between validation and INSERT
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->where('is_active', true),
            ],
            // Signed quantity: nonzero, up to 3 decimal places.
            // Max absolute value matches DECIMAL(15,3).
            'items.*.quantity' => [
                'required',
                'numeric',
                'not_in:0,0.000',          // zero correction is meaningless
                'min:-999999999999.999',
                'max:999999999999.999',
                'decimal:0,3',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan koreksi wajib diisi.',
            'reason.min' => 'Alasan koreksi minimal 5 karakter.',
            'items.required' => 'Koreksi harus memiliki setidaknya satu barang.',
            'items.min' => 'Koreksi harus memiliki setidaknya satu barang.',
            'items.*.product_id.exists' => 'Barang tidak ditemukan atau sudah tidak aktif.',
            'items.*.quantity.not_in' => 'Kuantitas koreksi tidak boleh nol.',
            'items.*.quantity.decimal' => 'Kuantitas koreksi maksimal 3 angka desimal.',
        ];
    }
}
