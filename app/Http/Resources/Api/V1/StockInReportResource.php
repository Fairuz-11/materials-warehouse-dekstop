<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Stock-in report — one row per confirmed stock_in item. */
class StockInReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tx = $this->stockTransaction;

        return [
            'id' => $this->id,
            'transaction_number' => $tx?->transaction_number,
            'transaction_date' => $tx?->transaction_date?->toDateString(),
            'product' => [
                'code' => $this->product?->code,
                'name' => $this->product?->name,
                'unit' => $this->product?->unit,
                'category' => $this->product?->category?->name,
            ],
            'quantity' => $this->quantity,
            'purchase_price' => $this->purchase_price,
            'total_purchase' => $this->total_purchase,
            'reason' => $tx?->reason,
            'confirmed_by' => $tx?->createdBy?->name,
        ];
    }
}
