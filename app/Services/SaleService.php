<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\ProductUnit;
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
 *   Each item locks its product row (lockForUpdate), resolves the chosen
 *   unit (unit_id), computes quantity_base via BCMath, deducts stock in
 *   base units, records a StockMovement, and saves unit snapshots on the
 *   SaleItem. All within one DB transaction.
 *
 *   Unit resolution:
 *     - unit_id NULL  → factor 1, price from products.selling_price (legacy)
 *     - unit_id set   → factor from product_units.conversion_factor,
 *                       price from product_units.selling_price with
 *                       fallback to products.selling_price
 *
 * CANCEL (Opsi A — direct restock):
 *   Each item is reversed using the STORED quantity_base (fallback to
 *   quantity for legacy rows created before multi-unit). The current
 *   conversion_factor is NEVER used for cancellation — restock always
 *   matches what was originally deducted. A corrective StockMovement
 *   (positive quantity, movement_type = 'sale_void') is inserted.
 *
 * DEADLOCK PREVENTION:
 *   Items are processed in product_id ASC order in both create and cancel,
 *   matching StockService's locking discipline.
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
     *     items: array<array{product_id: int, quantity: float, unit_id: int|null}>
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

            $totalAmount = '0';

            foreach ($sortedItems as $itemData) {
                $product = Product::lockForUpdate()->findOrFail($itemData['product_id']);

                if (! $product->is_active) {
                    throw new RuntimeException("Barang '{$product->name}' sudah tidak aktif.");
                }

                // ── Resolve unit ──────────────────────────────────────────
                $unitId = $itemData['unit_id'] ?? null;
                $factor = '1.000000'; // base-unit default (legacy)
                $unitNameSnapshot = null;
                $unitIdSnapshot = null;

                if ($unitId !== null) {
                    $unit = ProductUnit::find($unitId);

                    if (! $unit || (int) $unit->product_id !== (int) $product->id) {
                        throw new RuntimeException(
                            "Satuan (ID {$unitId}) tidak dimiliki oleh barang '{$product->name}'."
                        );
                    }

                    if (! $unit->is_active) {
                        throw new RuntimeException(
                            "Satuan '{$unit->name}' untuk barang '{$product->name}' sudah tidak aktif."
                        );
                    }

                    $factor = (string) $unit->conversion_factor;
                    $unitNameSnapshot = $unit->name;
                    $unitIdSnapshot = $unit->id;
                }

                // ── quantity_base via BCMath — no float rounding error ─────
                $qty = (string) $itemData['quantity'];
                $quantityBase = bcmul($qty, $factor, 3);

                // ── Stock deduction in base units ─────────────────────────
                $stockBefore = (float) $product->current_stock;
                $stockAfter = round($stockBefore - (float) $quantityBase, 3);

                if ($stockAfter < 0) {
                    throw new InsufficientStockException(
                        "Stok barang '{$product->name}' tidak mencukupi. "
                        ."Stok: {$stockBefore}, dibutuhkan: {$quantityBase}"
                        .($unitNameSnapshot ? " ({$qty} {$unitNameSnapshot})." : '.')
                    );
                }

                // ── Price: from the selected unit, fallback to product ────
                $unitPrice = null;
                if ($unitId !== null) {
                    $unit = ProductUnit::find($unitId);
                    $unitPrice = $unit->selling_price !== null
                        ? (string) $unit->selling_price
                        : ($product->selling_price !== null ? (string) $product->selling_price : '0');
                } else {
                    $unitPrice = (string) ($product->selling_price ?? 0);
                }

                // subtotal = quantity × unit_price, in BCMath (2 dp)
                $subtotal = bcmul($qty, $unitPrice, 2);
                $totalAmount = bcadd($totalAmount, $subtotal, 2);

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'unit_id' => $unitIdSnapshot,
                    'quantity' => $itemData['quantity'],
                    'quantity_base' => $quantityBase,
                    'conversion_factor_snapshot' => $factor,
                    'unit_name_snapshot' => $unitNameSnapshot,
                    'unit_price' => $unitPrice,
                    'unit_price_snapshot' => $unitPrice,
                    'subtotal' => $subtotal,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                ]);

                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => Sale::class,
                    'source_id' => $sale->id,
                    'movement_type' => 'sale',
                    'quantity' => -$quantityBase,   // signed, base unit
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => $data['note'] ?? null,
                    'user_id' => $cashier->id,
                    'unit_id' => $unitIdSnapshot,
                    'quantity_base' => $quantityBase,
                    'unit_name_snapshot' => $unitNameSnapshot,
                ]);

                $product->getConnection()
                    ->table('products')
                    ->where('id', $product->id)
                    ->update(['current_stock' => $stockAfter]);
            }

            $amountPaid = isset($data['amount_paid']) ? (float) $data['amount_paid'] : null;

            // Validate payment covers the total — checked here (not in FormRequest)
            // because total is only known after all items are processed.
            if ($amountPaid !== null && bccomp((string) $amountPaid, $totalAmount, 2) === -1) {
                throw new RuntimeException(
                    "Jumlah pembayaran ({$amountPaid}) kurang dari total transaksi ({$totalAmount})."
                );
            }

            $changeAmount = $amountPaid !== null
                ? bcsub((string) $amountPaid, $totalAmount, 2)
                : null;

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
     * Restock uses the STORED quantity_base (with fallback to quantity for
     * legacy rows). The CURRENT conversion factor is never consulted —
     * the restock always matches exactly what was deducted at sale time,
     * even if the unit's factor has since been edited.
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

                // Restock from the STORED base quantity.
                // Legacy rows (created before multi-unit) have NULL quantity_base —
                // fall back to quantity which was itself in base units.
                $restoreBase = $item->quantity_base !== null
                    ? (string) $item->quantity_base
                    : (string) $item->quantity;

                $stockBefore = (float) $product->current_stock;
                $stockAfter = round($stockBefore + (float) $restoreBase, 3);

                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => Sale::class,
                    'source_id' => $lockedSale->id,
                    'movement_type' => 'sale_void',
                    'quantity' => $restoreBase,  // positive — restoring stock (base unit)
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => "Pembatalan penjualan #{$lockedSale->sale_number}",
                    'user_id' => $cancelledBy->id,
                    'unit_id' => $item->unit_id,
                    'quantity_base' => $item->quantity_base,
                    'unit_name_snapshot' => $item->unit_name_snapshot,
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
