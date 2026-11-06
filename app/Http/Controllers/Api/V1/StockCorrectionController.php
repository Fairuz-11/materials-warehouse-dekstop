<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreStockCorrectionRequest;
use App\Http\Resources\Api\V1\StockTransactionResource;
use App\Models\StockTransaction;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Stock correction endpoint.
 *
 * A correction is a StockTransaction with type = 'correction' that is
 * immediately confirmed (no draft state). It uses StockService::applyCorrection()
 * which enforces the same consistency contract as all other stock changes:
 *   lockForUpdate → validate → movement → update current_stock → commit.
 *
 * Corrections cannot edit or delete historical transactions. They create a new
 * transaction that is linked to the same stock_movements audit trail.
 */
class StockCorrectionController extends Controller
{
    public function __construct(private readonly StockService $stockService) {}

    /**
     * POST /api/v1/stock-corrections
     *
     * Creates and immediately confirms a correction transaction.
     * Returns HTTP 200 if the same idempotency_key was already processed.
     * Returns HTTP 201 for new corrections.
     */
    public function store(StoreStockCorrectionRequest $request): JsonResponse
    {
        try {
            $transaction = $this->stockService->applyCorrection(
                $request->validated(),
                $request->user()
            );
        } catch (InsufficientStockException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $transaction->load(['items.product', 'createdBy', 'confirmedBy']);

        return response()->json([
            'message' => 'Koreksi stok berhasil diterapkan.',
            'transaction' => new StockTransactionResource($transaction),
        ], 201);
    }

    /**
     * GET /api/v1/stock-corrections/{stockTransaction}
     *
     * Returns detail of a correction transaction. Uses route model binding;
     * access is restricted to corrections only (type guard below).
     */
    public function show(StockTransaction $stockTransaction): JsonResponse
    {
        if ($stockTransaction->type !== StockTransaction::TYPE_CORRECTION) {
            abort(404, 'Transaksi koreksi tidak ditemukan.');
        }

        $stockTransaction->load(['items.product', 'createdBy', 'confirmedBy']);

        return response()->json([
            'transaction' => new StockTransactionResource($stockTransaction),
        ]);
    }
}
