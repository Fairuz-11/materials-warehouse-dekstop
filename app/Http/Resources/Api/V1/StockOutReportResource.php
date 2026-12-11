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
            // quantity = amount in the unit used at time of transaction (always positive for display)
            'quantity' => abs((float) $this->quantity),
            // quantity_base = absolute amount in base unit (NULL for legacy rows)
            'quantity_base' => $this->quantity_base !== null
                ? abs((float) $this->quantity_base)
                : null,
            'unit_name_snapshot' => $this->unit_name_snapshot,
            'conversion_factor_snapshot' => $this->conversion_factor_snapshot,
            'reason' => $tx?->reason,
            'confirmed_by' => $tx?->createdBy?->name,
        ];
    }
}
