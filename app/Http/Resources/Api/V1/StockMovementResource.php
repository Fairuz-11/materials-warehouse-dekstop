<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serialises a StockMovement for API responses.
 *
 * quantity is signed: positive = stock added, negative = stock removed.
 * stock_after = stock_before + quantity (always consistent).
 *
 * source is the StockTransaction that triggered this movement (polymorphic).
 * movement_type distinguishes: stock_in, stock_out, stock_opname, correction.
 */
class StockMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => [
                'id' => $this->product?->id,
                'code' => $this->product?->code,
                'name' => $this->product?->name,
                'unit' => $this->product?->unit,
            ],
            'movement_type' => $this->movement_type,
            // quantity = signed change in base unit
            'quantity' => $this->quantity,
            // quantity_base = absolute amount in base unit (NULL for legacy rows)
            'quantity_base' => $this->quantity_base,
            // unit_name_snapshot = unit used at the time of the transaction (NULL = base unit)
            'unit_name_snapshot' => $this->unit_name_snapshot,
            'stock_before' => $this->stock_before,
            'stock_after' => $this->stock_after,
            'reason' => $this->reason,
            'source' => $this->when(
                $this->relationLoaded('source'),
                fn () => [
                    'type' => class_basename($this->source_type),
                    'id' => $this->source_id,
                    'transaction_number' => $this->source?->transaction_number,
                ]
            ),
            'performed_by' => [
                'id' => $this->user?->id,
                'name' => $this->user?->name,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
