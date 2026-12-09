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
 * CREATE:
 *   A sale is immediately confirmed — no draft state.
 *   Each item locks its product row (lockForUpdate), checks stock,
 *   records a StockMovement, and updates products.current_stock.
 *   All within one DB transaction.
 *
 * CANCEL (Opsi A — direct restock):
 *   Each item is reversed: product is locked, stock restored, a
 *   corrective StockMovement (positive quantity, movement_type = 'sale_void')
 *   is inserted. The sale is flagged with cancelled_at / cancelled_by.
 *   All in one DB transaction — rollback on any failure.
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
     *     amount_paid: float|null,
     *     items: array<array{product_id: int, quantity: float}>
     * } $data
     *
     * @throws InsufficientStockException
     * @throws RuntimeException
     */
    public function createSale(array $data, User $cashier): Sale
    {
        return DB::transaction(function () use ($data, $cashier): Sale {
            if (! empty($data['idempotency_key'])) {
                $existing = Sale::where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing->load(['items.product', 'cashier']);
                }
            }

            // Lock products in stable (product_id ASC) order — prevents deadlocks
            $sortedItems = collect($data['items'])->sortBy('product_id')->values();

            $sale = Sale::create([
                'sale_number' => $this->numberService->generate(),
                'cashier_id' => $cashier->id,
                'total_amount' => 0,
                'amount_paid' => isset($data['amount_paid']) ? (float) $data['amount_paid'] : null,
                'change_amount' => null, // computed below once total is known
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

            $amountPaid = isset($data['amount_paid']) ? (float) $data['amount_paid'] : null;

            // Validate payment covers the total — checked here (not in FormRequest)
            // because total is only known after all items are processed.
            if ($amountPaid !== null && $amountPaid < $totalAmount) {
                throw new RuntimeException(
                    "Jumlah pembayaran ({$amountPaid}) kurang dari total transaksi ({$totalAmount})."
                );
            }

            $changeAmount = $amountPaid !== null ? round($amountPaid - $totalAmount, 2) : null;

            $sale->update([
                'total_amount' => $totalAmount,
                'change_amount' => $changeAmount,
            ]);

            return $sale->load(['items.product', 'cashier']);
        });
    }

    /**
     * Cancel a confirmed sale and restore stock (Opsi A — direct restock).
     *
     * Each item creates a 'sale_void' StockMovement with positive quantity.
     * The sale is flagged but kept as an immutable audit record.
     *
     * @throws RuntimeException when sale is already cancelled
     */
    public function cancelSale(Sale $sale, User $cancelledBy): Sale
    {
        return DB::transaction(function () use ($sale, $cancelledBy): Sale {
            // Lock the sale row to prevent concurrent cancellations
            $lockedSale = Sale::lockForUpdate()->findOrFail($sale->id);

            if ($lockedSale->isCancelled()) {
                return $lockedSale->load(['items.product', 'cashier', 'cancelledBy']);
            }

            // Load items and lock products in stable order
            $items = $lockedSale->items()->with('product')->orderBy('product_id')->get();

            foreach ($items as $item) {
                $product = Product::lockForUpdate()->findOrFail($item->product_id);

                $stockBefore = (float) $product->current_stock;
                $stockAfter = $stockBefore + (float) $item->quantity;

                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => Sale::class,
                    'source_id' => $lockedSale->id,
                    'movement_type' => 'sale_void',
                    'quantity' => (float) $item->quantity,  // positive — restoring stock
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => "Pembatalan penjualan #{$lockedSale->sale_number}",
                    'user_id' => $cancelledBy->id,
                ]);

                $product->getConnection()
                    ->table('products')
                    ->where('id', $product->id)
                    ->update(['current_stock' => $stockAfter]);
            }

            $lockedSale->update([
                'cancelled_at' => now(),
                'cancelled_by' => $cancelledBy->id,
            ]);

            return $lockedSale->load(['items.product', 'cashier', 'cancelledBy']);
        });
    }
}
