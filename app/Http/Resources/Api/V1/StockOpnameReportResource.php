<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Stock opname report — one row per opname with item details. */
class StockOpnameReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->whenLoaded('items', function () {
            return $this->items->map(fn ($item) => [
                'product' => [
                    'code' => $item->product?->code,
                    'name' => $item->product?->name,
                    'unit' => $item->product?->unit,
                ],
                'system_stock' => $item->system_stock,
                'physical_stock' => $item->physical_stock,
                'difference' => $item->difference,
                'difference_reason' => $item->difference_reason,
            ]);
        });

        // Calculate total difference from items
        $totalDifference = 0;
        if ($this->relationLoaded('items')) {
            foreach ($this->items as $item) {
                if ($item->difference !== null) {
                    $totalDifference += (float) $item->difference;
                }
            }
        }

        return [
            'id' => $this->id,
            'opname_number' => $this->opname_number,
            'opname_date' => $this->opname_date?->toDateString(),
            'status' => $this->status,
            'note' => $this->note,
            'items_count' => $this->items_count,
            'total_difference' => $totalDifference,
            'created_by' => $this->createdBy?->name,
            'confirmed_by' => $this->confirmedBy?->name,
            'items' => $items,
        ];
    }
}
