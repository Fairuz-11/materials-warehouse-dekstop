<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dashboard summary resource — a single object, not a collection.
 *
 * Stock-in and stock-out totals cover the current calendar month
 * (first day of month → now) and only count confirmed transactions.
 */
class DashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'total_active_products' => $this['total_active_products'],
            'total_low_stock' => $this['total_low_stock'],
            'total_out_of_stock' => $this['total_out_of_stock'],
            'total_stock_in_this_month' => $this['total_stock_in_this_month'],
            'total_stock_out_this_month' => $this['total_stock_out_this_month'],
            'total_categories' => $this['total_categories'],
            'recent_activities' => $this['recent_activities'],
            'period' => $this['period'],
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
