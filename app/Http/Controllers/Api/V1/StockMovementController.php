<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StockMovementResource;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Read-only access to the stock_movements audit log.
 *
 * Movements are immutable: no POST, PUT, or DELETE endpoints exist here.
 * Every stock change originates from StockService or OpnameService.
 */
class StockMovementController extends Controller
{
    /**
     * GET /api/v1/stock-movements
     *
     * Filters (all optional):
     *   product_id=1
     *   movement_type=stock_in|stock_out|stock_opname|correction
     *   user_id=1
     *   date_from=YYYY-MM-DD    inclusive lower bound on created_at
     *   date_to=YYYY-MM-DD      inclusive upper bound on created_at
     *   per_page=15             1–100, default 15
     *
     * Ordered newest-first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'movement_type' => [
                'sometimes',
                'string',
                'in:stock_in,stock_out,stock_opname,correction,sale,sale_void',
            ],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockMovement::with(['product', 'user', 'source'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->product_id);
        }

        if ($request->filled('movement_type')) {
            $query->where('movement_type', $request->movement_type);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->user_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return StockMovementResource::collection($query->paginate($perPage));
    }

    /**
     * GET /api/v1/stock-movements/{stockMovement}
     */
    public function show(StockMovement $stockMovement): JsonResponse
    {
        $stockMovement->load(['product', 'user', 'source']);

        return response()->json([
            'movement' => new StockMovementResource($stockMovement),
        ]);
    }
}
