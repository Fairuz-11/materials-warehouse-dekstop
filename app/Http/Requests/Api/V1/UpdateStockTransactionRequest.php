<?php

namespace App\Http\Requests\Api\V1;

use App\Models\StockTransaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateStockTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var StockTransaction $tx */
        $tx = $this->route('stockTransaction');

        return $this->user()->isAdminGudang() && $tx->isDraft();
    }

    public function rules(): array
    {
        return [
            'transaction_date' => ['sometimes', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => [
                'required_with:items',
                'integer',
                Rule::exists('products', 'id')->where('is_active', true),
            ],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0', 'max:999999999999.999', 'decimal:0,3'],
            'items.*.purchase_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'items.*.unit_id' => ['sometimes', 'nullable', 'integer', 'exists:product_units,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.product_id.exists' => 'Barang tidak ditemukan atau sudah tidak aktif.',
            'items.*.quantity.gt' => 'Kuantitas harus lebih dari nol.',
            'items.*.unit_id.exists' => 'Satuan tidak ditemukan.',
        ];
    }

    /** Cross-field: unit must belong to the product and be active. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach ($this->input('items', []) as $index => $item) {
                $unitId = $item['unit_id'] ?? null;
                $productId = $item['product_id'] ?? null;

                if (! $unitId || ! $productId) {
                    continue;
                }

                $unit = \DB::table('product_units')
                    ->where('id', $unitId)
                    ->first();

                if (! $unit) {
                    continue;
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
