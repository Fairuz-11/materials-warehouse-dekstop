<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Stock report — current stock state per product. */
class StockReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $condition = 'normal';
        if ((float) $this->current_stock === 0.0) {
            $condition = 'out_of_stock';
        } elseif ((float) $this->current_stock > 0 && bccomp((string) $this->current_stock, (string) $this->min_stock, 3) <= 0) {
            $condition = 'low_stock';
        }

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category?->name,
            'unit' => $this->unit,
            'current_stock' => $this->current_stock,
            'min_stock' => $this->min_stock,
            'stock_condition' => $condition,
            'purchase_price' => $this->purchase_price,
            'selling_price' => $this->selling_price,
        ];
    }
}
