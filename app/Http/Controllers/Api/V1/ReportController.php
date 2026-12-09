<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\SaleReportResource;
use App\Http\Resources\Api\V1\StockInReportResource;
use App\Http\Resources\Api\V1\StockMovementResource;
use App\Http\Resources\Api\V1\StockOpnameReportResource;
use App\Http\Resources\Api\V1\StockOutReportResource;
use App\Http\Resources\Api\V1\StockReportResource;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Reports API — 5 read-only endpoints.
 *
 * All reports are admin_gudang only (enforced via route middleware).
 * Only confirmed transactions/movements are included in stock-related reports.
 */
class ReportController extends Controller
{
    // ── 1. Laporan stok saat ini ──────────────────────────────────────────

    /**
     * GET /api/v1/reports/stock
     *
     * Filters: category_id, product_id, stock_condition (normal|low_stock|out_of_stock), search, per_page
     */
    public function stock(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'stock_condition' => ['sometimes', 'string', 'in:normal,low_stock,out_of_stock'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Product::with('category:id,name')
            ->active()
            ->select(['id', 'code', 'name', 'category_id', 'unit', 'purchase_price', 'selling_price', 'min_stock', 'current_stock', 'is_active'])
            ->orderBy('name');

        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->category_id);
        }

        if ($request->filled('product_id')) {
            $query->where('id', (int) $request->product_id);
        }

        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%");
            });
        }

        match ($request->input('stock_condition')) {
            'low_stock' => $query->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'min_stock'),
            'out_of_stock' => $query->where('current_stock', 0),
            'normal' => $query->whereColumn('current_stock', '>', 'min_stock'),
            default => null,
        };

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockReportResource::collection($query->paginate($perPage));
    }

    // ── 2. Laporan pergerakan stok ────────────────────────────────────────

    /**
     * GET /api/v1/reports/stock-movements
     *
     * Filters: date_from, date_to, product_id, category_id, movement_type, user_id, per_page
     */
    public function stockMovements(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'movement_type' => ['sometimes', 'string', 'in:stock_in,stock_out,stock_opname,correction,sale,sale_void'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockMovement::with(['product.category', 'user:id,name', 'source'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', (int) $request->category_id));
        }
        if ($request->filled('movement_type')) {
            $query->where('movement_type', $request->movement_type);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->user_id);
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockMovementResource::collection($query->paginate($perPage));
    }

    // ── 3. Laporan stok masuk ────────────────────────────────────────────

    /**
     * GET /api/v1/reports/stock-in
     *
     * Filters: date_from, date_to, product_id, category_id, user_id, per_page
     * Only confirmed stock_in transactions.
     */
    public function stockIn(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockTransactionItem::with([
            'product.category:id,name',
            'stockTransaction.createdBy:id,name',
        ])
            ->whereHas('stockTransaction', function ($q) use ($request) {
                $q->where('type', StockTransaction::TYPE_IN)
                    ->where('status', StockTransaction::STATUS_CONFIRMED);

                if ($request->filled('date_from')) {
                    $q->whereDate('transaction_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $q->whereDate('transaction_date', '<=', $request->date_to);
                }
                if ($request->filled('user_id')) {
                    $q->where('confirmed_by', (int) $request->user_id);
                }
            });

        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', (int) $request->category_id));
        }

        $query->orderByDesc('id');

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockInReportResource::collection($query->paginate($perPage));
    }

    // ── 4. Laporan stok keluar ───────────────────────────────────────────

    /**
     * GET /api/v1/reports/stock-out
     *
     * Filters: date_from, date_to, product_id, category_id, user_id, per_page
     * Only confirmed stock_out transactions.
     */
    public function stockOut(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockTransactionItem::with([
            'product.category:id,name',
            'stockTransaction.createdBy:id,name',
        ])
            ->whereHas('stockTransaction', function ($q) use ($request) {
                $q->where('type', StockTransaction::TYPE_OUT)
                    ->where('status', StockTransaction::STATUS_CONFIRMED);

                if ($request->filled('date_from')) {
                    $q->whereDate('transaction_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $q->whereDate('transaction_date', '<=', $request->date_to);
                }
                if ($request->filled('user_id')) {
                    $q->where('confirmed_by', (int) $request->user_id);
                }
            });

        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', (int) $request->category_id));
        }

        $query->orderByDesc('id');

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockOutReportResource::collection($query->paginate($perPage));
    }

    // ── 5. Laporan stock opname ───────────────────────────────────────────

    /**
     * GET /api/v1/reports/stock-opnames
     *
     * Filters: date_from, date_to, status, user_id, product_id, per_page
     */
    public function stockOpnames(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'status' => ['sometimes', 'string', 'in:draft,confirmed,cancelled'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockOpname::with(['createdBy:id,name', 'confirmedBy:id,name', 'items.product:id,code,name,unit'])
            ->withCount('items')
            ->orderByDesc('opname_date')
            ->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('opname_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('opname_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('user_id')) {
            $query->where('created_by', (int) $request->user_id);
        }
        if ($request->filled('product_id')) {
            $query->whereHas('items', fn ($q) => $q->where('product_id', (int) $request->product_id));
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockOpnameReportResource::collection($query->paginate($perPage));
    }

    // ── 6. Laporan penjualan ──────────────────────────────────────────────

    /**
     * GET /api/v1/reports/sales
     *
     * Filters: date_from, date_to, cashier_id, include_cancelled, per_page
     * Admin gudang only (enforced by route middleware).
     */
    public function sales(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'cashier_id' => ['sometimes', 'integer', 'exists:users,id'],
            'include_cancelled' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Sale::with(['cashier:id,name', 'cancelledBy:id,name', 'items.product:id,code,name,unit'])
            ->withCount('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('cashier_id')) {
            $query->where('cashier_id', (int) $request->cashier_id);
        }
        if (! $request->boolean('include_cancelled', false)) {
            $query->whereNull('cancelled_at');
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return SaleReportResource::collection($query->paginate($perPage));
    }
}
