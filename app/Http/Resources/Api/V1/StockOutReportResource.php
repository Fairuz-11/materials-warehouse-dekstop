<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Stock-out report — one row per confirmed stock_out item. */
class StockOutReportResource extends JsonResource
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
            'quantity' => abs((float) $this->quantity),
            'reason' => $tx?->reason,
            'confirmed_by' => $tx?->createdBy?->name,
        ];
    }
}
