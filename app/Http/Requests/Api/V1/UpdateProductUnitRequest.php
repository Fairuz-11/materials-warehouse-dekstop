<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdminGudang();
    }

    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('item');
        /** @var ProductUnit $unit */
        $unit = $this->route('unit');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:30',
                Rule::unique('product_units', 'name')
                    ->where('product_id', $product->id)
                    ->ignore($unit->id),
            ],
            'conversion_factor' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'is_base_unit' => ['sometimes', 'boolean'],
            'selling_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'purchase_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'Nama satuan sudah digunakan untuk barang ini.',
            'conversion_factor.gt' => 'Faktor konversi harus lebih dari nol.',
            'conversion_factor.decimal' => 'Faktor konversi maksimal 6 angka desimal.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            /** @var ProductUnit $unit */
            $unit = $this->route('unit');

            // Determine the effective is_base_unit and conversion_factor after update
            $isBase = isset($this->is_base_unit)
                ? filter_var($this->input('is_base_unit'), FILTER_VALIDATE_BOOLEAN)
                : $unit->is_base_unit;

            $factor = $this->has('conversion_factor')
                ? (float) $this->input('conversion_factor')
                : (float) $unit->conversion_factor;

            if ($isBase && $factor !== 1.0) {
                $v->errors()->add('conversion_factor', 'Satuan dasar harus memiliki faktor konversi 1.');
            }
        });
    }
}
