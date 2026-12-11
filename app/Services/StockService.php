<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single service responsible for ALL stock mutations.
 *
 * No controller, job, or other service may update products.current_stock
 * directly. Every change goes through confirmTransaction() which enforces
 * the 8-step consistency contract defined in the migration comment.
 *
 * CONSISTENCY CONTRACT:
 * 1. Begin DB transaction
 * 2. Lock the StockTransaction row (concurrent confirmation prevention)
 * 3. Load items sorted by product_id ASC (deadlock prevention)
 * 4. Per item: lockForUpdate on Product
 * 5. Resolve unit conversion:
 *      - unit_id NULL  → factor = 1  (legacy / base-unit path, backward compat)
 *      - unit_id set   → load ProductUnit, verify active + same product
 *    quantity_base = bcmul(quantity, factor, 3)   — BCMath, no float rounding
 * 6. stock_after = stock_before + signed(quantity_base)
 * 7. Reject if stock_after < 0 (InsufficientStockException)
 * 8. Write snapshots on the StockTransactionItem row
 * 9. INSERT StockMovement (all values in base units)
 * 10. UPDATE products.current_stock = stock_after
 * 11. Transition StockTransaction status → confirmed
 * 12. Commit (rollback on any exception)
 *
 * UNIT SEMANTICS:
 *   item.quantity              — amount in the user-chosen display unit
 *   item.quantity_base         — amount converted to base unit (drives stock change)
 *   item.conversion_factor_snapshot — factor frozen at confirmation time
 *   item.unit_name_snapshot    — unit name frozen at confirmation time
 *   stock_movement.quantity    — signed, always in base unit
 *   products.current_stock     — always in base unit
 *
 * BACKWARD COMPATIBILITY:
 *   Requests that do not send unit_id produce NULL snapshot columns and
 *   behave identically to the pre-multi-unit code (factor = 1, quantity_base = quantity).
 */
class StockService
{
    /**
     * Confirm a draft transaction and apply all stock changes atomically.
     *
     * @throws InsufficientStockException when stock_out would make any product negative
     * @throws RuntimeException when items are missing or a unit is invalid
     */
    public function confirmTransaction(StockTransaction $transaction, User $confirmedBy): StockTransaction
    {
        return DB::transaction(function () use ($transaction, $confirmedBy): StockTransaction {
            // ── Step 1: Lock transaction row ─────────────────────────────
            /** @var StockTransaction $tx */
            $tx = StockTransaction::lockForUpdate()->findOrFail($transaction->id);

            if (! $tx->isDraft()) {
                // Already confirmed or cancelled — idempotent return
                return $tx->load(['items.product', 'createdBy', 'confirmedBy']);
            }

            // ── Step 3: Load items sorted by product_id (deadlock prevention) ──
            $items = $tx->items()->with('product')->get()->sortBy('product_id')->values();

            if ($items->isEmpty()) {
                throw new RuntimeException(
                    'Transaksi tidak memiliki item. Tambahkan barang sebelum mengonfirmasi.'
                );
            }

            // ── Steps 4–10: Per item ──────────────────────────────────────
            foreach ($items as $item) {
                /** @var Product $product */
                $product = Product::lockForUpdate()->findOrFail($item->product_id);

                if (! $product->is_active) {
                    throw new RuntimeException(
                        "Barang '{$product->name}' sudah tidak aktif dan tidak dapat ditransaksikan."
                    );
                }

                // ── Step 5: Resolve unit conversion ──────────────────────
                $unitId = $item->unit_id;
                $factor = '1.000000'; // base-unit default
                $unitNameSnapshot = null;
                $unitIdSnapshot = null;

                if ($unitId !== null) {
                    /** @var ProductUnit|null $unit */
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

                // ── quantity_base via BCMath — no float rounding error ────
                $quantityBase = (float) bcmul((string) $item->quantity, $factor, 3);

                // ── Step 6: Stock arithmetic (base units only) ────────────
                $stockBefore = (float) $product->current_stock;
                $signedQty = $this->signedQuantity($tx->type, $quantityBase);
                $stockAfter = round($stockBefore + $signedQty, 3);

                // ── Step 7: Reject negative stock ─────────────────────────
                if ($stockAfter < 0) {
                    throw new InsufficientStockException(
                        "Stok barang '{$product->name}' tidak mencukupi. "
                        ."Stok saat ini: {$stockBefore}, dibutuhkan: ".abs($signedQty).'.'
                    );
                }

                // ── Step 8: Write snapshots on item row ───────────────────
                $item->update([
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'quantity_base' => $quantityBase,
                    'conversion_factor_snapshot' => $factor,
                    'unit_name_snapshot' => $unitNameSnapshot,
                ]);

                // ── Step 9: Insert StockMovement ──────────────────────────
                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => StockTransaction::class,
                    'source_id' => $tx->id,
                    'movement_type' => $tx->type,
                    'quantity' => $signedQty,       // signed, base unit
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => $tx->reason,
                    'user_id' => $confirmedBy->id,
                    'unit_id' => $unitIdSnapshot,
                    'quantity_base' => $quantityBase,
                    'unit_name_snapshot' => $unitNameSnapshot,
                ]);

                // ── Step 10: Update product stock ─────────────────────────
                $product->getConnection()
                    ->table('products')
                    ->where('id', $product->id)
                    ->update(['current_stock' => $stockAfter]);
            }

            // ── Step 11: Transition status ────────────────────────────────
            $tx->update([
                'status' => StockTransaction::STATUS_CONFIRMED,
                'confirmed_by' => $confirmedBy->id,
                'confirmed_at' => now(),
            ]);

            return $tx->load(['items.product', 'createdBy', 'confirmedBy']);
        });
    }

    /**
     * Apply a stock correction atomically.
     *
     * Corrections always use signed base-unit quantities sent directly by the
     * client. No unit conversion is applied — corrections operate in the base
     * unit to keep the logic simple and auditable.
     *
     * @param  array{
     *   transaction_date: string,
     *   reason: string,
     *   note: string|null,
     *   idempotency_key: string|null,
     *   items: array<array{product_id: int, quantity: float}>
     * } $data
     *
     * @throws InsufficientStockException
     * @throws RuntimeException
     */
    public function applyCorrection(array $data, User $performedBy): StockTransaction
    {
        return DB::transaction(function () use ($data, $performedBy): StockTransaction {
            // API-level idempotency
            if (! empty($data['idempotency_key'])) {
                $existing = StockTransaction::where('idempotency_key', $data['idempotency_key'])
                    ->where('type', StockTransaction::TYPE_CORRECTION)
                    ->where('status', StockTransaction::STATUS_CONFIRMED)
                    ->first();

                if ($existing) {
                    return $existing->load(['items.product', 'createdBy', 'confirmedBy']);
                }
            }

            // Sort by product_id (deadlock prevention)
            $sortedItems = collect($data['items'])->sortBy('product_id')->values();

            $transactionNumber = (new TransactionNumberService)->generate('correction');

            /** @var StockTransaction $tx */
            $tx = StockTransaction::create([
                'transaction_number' => $transactionNumber,
                'type' => StockTransaction::TYPE_CORRECTION,
                'status' => StockTransaction::STATUS_CONFIRMED,
                'transaction_date' => $data['transaction_date'],
                'note' => $data['note'] ?? null,
                'reason' => $data['reason'],
                'created_by' => $performedBy->id,
                'confirmed_by' => $performedBy->id,
                'confirmed_at' => now(),
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);

            foreach ($sortedItems as $itemData) {
                /** @var Product $product */
                $product = Product::lockForUpdate()->findOrFail($itemData['product_id']);

                if (! $product->is_active) {
                    throw new RuntimeException(
                        "Barang '{$product->name}' sudah tidak aktif dan tidak dapat dikoreksi."
                    );
                }

                // Correction quantity is a signed base-unit delta — no conversion
                $signedQty = (float) $itemData['quantity'];
                $stockBefore = (float) $product->current_stock;
                $stockAfter = round($stockBefore + $signedQty, 3);

                if ($stockAfter < 0) {
                    throw new InsufficientStockException(
                        "Koreksi akan membuat stok '{$product->name}' negatif. "
                        ."Stok saat ini: {$stockBefore}, koreksi: {$signedQty}."
                    );
                }

                StockTransactionItem::create([
                    'stock_transaction_id' => $tx->id,
                    'product_id' => $product->id,
                    'quantity' => $signedQty,
                    'purchase_price' => null,
                    'total_purchase' => null,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    // unit_id intentionally NULL — corrections are always base-unit
                ]);

                StockMovement::create([
                    'product_id' => $product->id,
                    'source_type' => StockTransaction::class,
                    'source_id' => $tx->id,
                    'movement_type' => StockTransaction::TYPE_CORRECTION,
                    'quantity' => $signedQty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => $data['reason'],
                    'user_id' => $performedBy->id,
                    // No unit snapshot for corrections
                ]);

                $product->getConnection()
                    ->table('products')
                    ->where('id', $product->id)
                    ->update(['current_stock' => $stockAfter]);
            }

            return $tx->load(['items.product', 'createdBy', 'confirmedBy']);
        });
    }

    /**
     * Cancel a draft transaction (no stock changes).
     *
     * @throws RuntimeException when transaction is already confirmed
     */
    public function cancelTransaction(StockTransaction $transaction, User $cancelledBy): StockTransaction
    {
        return DB::transaction(function () use ($transaction): StockTransaction {
            /** @var StockTransaction $tx */
            $tx = StockTransaction::lockForUpdate()->findOrFail($transaction->id);

            if ($tx->isConfirmed()) {
                throw new RuntimeException(
                    'Transaksi yang sudah dikonfirmasi tidak dapat dibatalkan langsung. '
                    .'Gunakan transaksi koreksi.'
                );
            }

            if ($tx->isCancelled()) {
                return $tx->load(['items.product', 'createdBy', 'confirmedBy']);
            }

            $tx->update(['status' => StockTransaction::STATUS_CANCELLED]);

            return $tx->load(['items.product', 'createdBy', 'confirmedBy']);
        });
    }

    /**
     * Convert a base-unit quantity to its signed form based on transaction type.
     *   stock_in  → positive
     *   stock_out → negative
     */
    private function signedQuantity(string $type, float $rawQuantity): float
    {
        return match ($type) {
            StockTransaction::TYPE_OUT => -abs($rawQuantity),
            default => abs($rawQuantity),
        };
    }
}
