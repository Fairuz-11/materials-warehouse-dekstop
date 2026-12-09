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
            'is_cancelled' => ['sometimes', 'boolean'],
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
        if ($request->has('is_cancelled')) {
            if ($request->boolean('is_cancelled')) {
                $query->whereNotNull('cancelled_at');
            } else {
                $query->whereNull('cancelled_at');
            }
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

        $sale->load(['cashier:id,name', 'items.product:id,code,name,unit', 'cancelledBy:id,name']);

        return response()->json(['sale' => new SaleResource($sale)]);
    }

    /**
     * POST /api/v1/kasir/sales/{sale}/cancel
     * Kasir can only cancel their own sales.
     */
    public function cancel(Request $request, Sale $sale): JsonResponse
    {
        if ($sale->cashier_id !== $request->user()->id) {
            abort(403, 'Anda hanya dapat membatalkan penjualan milik Anda sendiri.');
        }

        if ($sale->isCancelled()) {
            return response()->json(['message' => 'Penjualan ini sudah dibatalkan sebelumnya.'], 422);
        }

        try {
            $cancelled = $this->saleService->cancelSale($sale, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $cancelled->load(['cashier:id,name', 'items.product:id,code,name,unit', 'cancelledBy:id,name']);

        return response()->json([
            'message' => 'Penjualan berhasil dibatalkan dan stok telah dipulihkan.',
            'sale' => new SaleResource($cancelled),
        ]);
    }
}
