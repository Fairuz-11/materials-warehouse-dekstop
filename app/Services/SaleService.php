<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Processes POS sales atomically.
 *
 * A sale is always immediately confirmed — no draft state.
 * Each item locks its product row (lockForUpdate), checks stock,
 * records a StockMovement with source_type = Sale, and updates
 * products.current_stock. All within one DB transaction.
 *
 * Idempotency: if idempotency_key matches an existing sale, the
 * existing sale is returned without reprocessing.
 */
class SaleService
{
    public function __construct(
        private readonly SaleNumberService $numberService,
    ) {}

    /**
     * @param  array{
     *     note: string|null,
     *     idempotency_key: string|null,
     *     items: array<array{product_id: int, quantity: float}>
     * } $data
     *
     * @throws InsufficientStockException
     * @throws RuntimeException
     */
    public function createSale(array $data, User $cashier): Sale
    {
        return DB::transaction(function () use ($data, $cashier): Sale {
            // Idempotency: return existing sale if key already processed
            if (! empty($data['idempotency_key'])) {
                $existing = Sale::where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing->load(['items.product', 'cashier']);
                }
            }

            // Lock products in stable order to prevent deadlocks
            $sortedItems = collect($data['items'])->sortBy('product_id')->values();

            $sale = Sale::create([
                'sale_number' => $this->numberService->generate(),
                'cashier_id' => $cashier->id,
                'total_amount' => 0,
                'note' => $data['note'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);

            $totalAmount = 0;

            foreach ($sortedItems as $itemData) {
                $product = Product::lockForUpdate()->findOrFail($itemData['product_id']);

                if (! $product->is_active) {
                    throw new RuntimeException("Barang '{$product->name}' sudah tidak aktif.");
                }

                $qty = (float) $itemData['quantity'];
                $stockBefore = (float) $product->current_stock;
                $stockAfter = $stockBefore - $qty;

                if ($stockAfter < 0) {
                    throw new InsufficientStockException(
                        "Stok barang '{$product->name}' tidak mencukupi. "
                            ."Stok: {$stockBefore}, dibutuhkan: {$qty}."
                    );
                }

                $unitPrice = (float) ($product->selling_price ?? 0);
                $subtotal = round($qty * $unitPrice, 2);
                $totalAmount += $subtotal;

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                ]);

                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => Sale::class,
                    'source_id' => $sale->id,
                    'movement_type' => 'sale',
                    'quantity' => -$qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => $data['note'] ?? null,
                    'user_id' => $cashier->id,
                ]);

                $product->getConnection()
                    ->table('products')
                    ->where('id', $product->id)
                    ->update(['current_stock' => $stockAfter]);
            }

            $sale->update(['total_amount' => $totalAmount]);

            return $sale->load(['items.product', 'cashier']);
        });
    }
}
