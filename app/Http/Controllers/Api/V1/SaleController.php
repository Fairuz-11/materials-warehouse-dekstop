<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSaleRequest;
use App\Http\Resources\Api\V1\SaleResource;
use App\Models\Sale;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use RuntimeException;

/**
 * Kasir POS sales endpoints.
 * All routes in this controller are admin_kasir only (route middleware).
 */
class SaleController extends Controller
{
    public function __construct(private readonly SaleService $saleService) {}

    /**
     * GET /api/v1/kasir/sales
     * Kasir can only see their own sales.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Sale::with(['cashier:id,name', 'items.product:id,code,name,unit'])
            ->where('cashier_id', $request->user()->id)
            ->orderByDesc('created_at');

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return SaleResource::collection($query->paginate($perPage));
    }

    /**
     * POST /api/v1/kasir/sales
     * Creates and immediately processes a sale.
     */
    public function store(StoreSaleRequest $request): JsonResponse
    {
        try {
            $sale = $this->saleService->createSale($request->validated(), $request->user());
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Penjualan berhasil diproses.',
            'sale' => new SaleResource($sale),
        ], 201);
    }

    /**
     * GET /api/v1/kasir/sales/{sale}
     * Kasir can only view their own sales.
     */
    public function show(Request $request, Sale $sale): JsonResponse
    {
        if ($sale->cashier_id !== $request->user()->id) {
            abort(403, 'Anda hanya dapat melihat penjualan milik Anda sendiri.');
        }

        $sale->load(['cashier:id,name', 'items.product:id,code,name,unit']);

        return response()->json(['sale' => new SaleResource($sale)]);
    }
}
