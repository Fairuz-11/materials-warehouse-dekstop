<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sale_number' => $this->sale_number,
            'cashier' => [
                'id' => $this->cashier?->id,
                'name' => $this->cashier?->name,
            ],
            'total_amount' => $this->total_amount,
            'amount_paid' => $this->amount_paid,
            'change_amount' => $this->change_amount,
            'note' => $this->note,
            'is_cancelled' => $this->isCancelled(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancelled_by' => $this->whenLoaded('cancelledBy', fn () => $this->cancelledBy ? [
                'id' => $this->cancelledBy->id,
                'name' => $this->cancelledBy->name,
            ] : null),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product' => [
                    'id' => $item->product?->id,
                    'code' => $item->product?->code,
                    'name' => $item->product?->name,
                    'unit' => $item->product?->unit,
                ],
                // quantity = amount in the user-chosen unit (display)
                'quantity' => $item->quantity,
                // quantity_base = amount in base unit (NULL for legacy rows)
                'quantity_base' => $item->quantity_base,
                'unit_name_snapshot' => $item->unit_name_snapshot,
                'conversion_factor_snapshot' => $item->conversion_factor_snapshot,
                'unit_price' => $item->unit_price,
                'subtotal' => $item->subtotal,
                'stock_before' => $item->stock_before,
                'stock_after' => $item->stock_after,
            ])),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
