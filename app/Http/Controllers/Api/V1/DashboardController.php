<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\DashboardResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/dashboard
 *
 * Returns a summary of warehouse state:
 *   - Active product count
 *   - Low-stock product count (current_stock > 0 AND <= min_stock)
 *   - Out-of-stock product count (current_stock = 0)
 *   - Total stock-in quantity this month (confirmed only)
 *   - Total stock-out quantity this month (confirmed only)
 *   - 10 most recent stock movements
 *   - Total categories
 *
 * Definitions are non-overlapping:
 *   low_stock    → current_stock > 0 AND current_stock <= min_stock
 *   out_of_stock → current_stock = 0
 *   normal       → current_stock > min_stock (or min_stock = 0)
 */
class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $monthStart = now()->startOfMonth();

        // Single efficient queries — no N+1
        $totalActiveProducts = Product::active()->count();

        $totalLowStock = Product::active()
            ->where('current_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->count();

        $totalOutOfStock = Product::active()
            ->where('current_stock', 0)
            ->count();

        $totalCategories = Category::count();

        // Stock in/out this month — only confirmed transactions produce movements
        $totalStockIn = StockMovement::where('movement_type', 'stock_in')
            ->where('created_at', '>=', $monthStart)
            ->sum('quantity');

        $totalStockOut = StockMovement::where('movement_type', 'stock_out')
            ->where('created_at', '>=', $monthStart)
            ->sum('quantity');

        // Recent 10 movements with eager-loaded relations
        $recentActivities = StockMovement::with(['product:id,code,name,unit', 'user:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'product' => [
                    'code' => $m->product?->code,
                    'name' => $m->product?->name,
                ],
                'movement_type' => $m->movement_type,
                'quantity' => $m->quantity,
                'stock_after' => $m->stock_after,
                'performed_by' => $m->user?->name,
                'created_at' => $m->created_at?->toIso8601String(),
            ]);

        return response()->json(
            new DashboardResource([
                'total_active_products' => $totalActiveProducts,
                'total_low_stock' => $totalLowStock,
                'total_out_of_stock' => $totalOutOfStock,
                'total_stock_in_this_month' => $totalStockIn,
                'total_stock_out_this_month' => abs((float) $totalStockOut),
                'total_categories' => $totalCategories,
                'recent_activities' => $recentActivities,
                'period' => [
                    'from' => $monthStart->toDateString(),
                    'to' => now()->toDateString(),
                    'description' => 'Bulan berjalan (awal bulan sampai sekarang)',
                ],
            ])
        );
    }
}
