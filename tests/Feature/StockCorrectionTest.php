<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock Correction API — 11 scenarios.
 *
 * Routes under test:
 *   POST /api/v1/stock-corrections
 *   GET  /api/v1/stock-corrections/{id}
 */
class StockCorrectionTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────

    private function gudang(): User
    {
        return User::factory()->adminGudang()->create();
    }

    private function kasir(): User
    {
        return User::factory()->adminKasir()->create();
    }

    private function productWithStock(float $stock = 0): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create();
        $p->getConnection()
            ->table('products')
            ->where('id', $p->id)
            ->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    private function correctionPayload(
        int $productId,
        float $quantity,
        array $overrides = []
    ): array {
        return array_merge([
            'transaction_date' => now()->toDateString(),
            'reason' => 'Koreksi untuk keperluan test',
            'items' => [[
                'product_id' => $productId,
                'quantity' => $quantity,
            ]],
        ], $overrides);
    }

    // ── 1. Koreksi positif menambah stok ──────────────────────────────────

    public function test_koreksi_positif_menambah_stok(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(10);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, 5))
            ->assertStatus(201);

        $this->assertEquals(15, (float) $product->fresh()->current_stock);
        $this->assertSame(StockTransaction::TYPE_CORRECTION, $response->json('transaction.type'));
        $this->assertSame(StockTransaction::STATUS_CONFIRMED, $response->json('transaction.status'));
    }

    // ── 2. Koreksi negatif mengurangi stok ────────────────────────────────

    public function test_koreksi_negatif_mengurangi_stok(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(20);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, -7))
            ->assertStatus(201);

        $this->assertEquals(13, (float) $product->fresh()->current_stock);
    }

    // ── 3. Penolakan koreksi yang membuat stok negatif ────────────────────

    public function test_koreksi_yang_membuat_stok_negatif_ditolak(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(5);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, -10))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'negatif'));

        // Stok tidak berubah, tidak ada transaksi dibuat
        $this->assertEquals(5, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('stock_transactions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 4. Koreksi mencatat stock_before dan stock_after dengan benar ─────

    public function test_koreksi_mencatat_stock_before_dan_after(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(15);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, -4))
            ->assertStatus(201);

        $item = StockTransactionItem::first();
        $this->assertEquals(15, (float) $item->stock_before);
        $this->assertEquals(11, (float) $item->stock_after);
        $this->assertEquals(-4, (float) $item->quantity);

        $movement = StockMovement::first();
        $this->assertEquals(15, (float) $movement->stock_before);
        $this->assertEquals(11, (float) $movement->stock_after);
        $this->assertEquals(-4, (float) $movement->quantity);
        $this->assertSame(StockTransaction::TYPE_CORRECTION, $movement->movement_type);
    }

    // ── 5. Koreksi tanpa alasan ditolak ───────────────────────────────────

    public function test_koreksi_tanpa_alasan_ditolak(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(10);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', [
                'transaction_date' => now()->toDateString(),
                // reason intentionally missing
                'items' => [['product_id' => $product->id, 'quantity' => 5]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    // ── 6. Kuantitas nol ditolak ───────────────────────────────────────────

    public function test_kuantitas_nol_ditolak(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(10);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, 0))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);
    }

    // ── 7. admin_kasir tidak bisa membuat koreksi ─────────────────────────

    public function test_admin_kasir_tidak_bisa_membuat_koreksi(): void
    {
        $product = $this->productWithStock(10);

        $this->actingAs($this->kasir(), 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, 3))
            ->assertStatus(403);
    }

    // ── 8. Idempotency key mencegah koreksi ganda ─────────────────────────

    public function test_idempotency_key_mencegah_koreksi_ganda(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(20);
        $iKey = 'cor-ikey-'.uniqid();

        // First request
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload(
                $product->id, -5, ['idempotency_key' => $iKey]
            ))
            ->assertStatus(201);

        $this->assertEquals(15, (float) $product->fresh()->current_stock);

        // Duplicate request with same key
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload(
                $product->id, -5, ['idempotency_key' => $iKey]
            ))
            ->assertStatus(201); // returns existing, not a new one

        // Stock must not have changed again
        $this->assertEquals(15, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    // ── 9. Transaksi lama tetap tidak berubah ─────────────────────────────

    public function test_transaksi_lama_tidak_berubah_setelah_koreksi(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);

        // Original stock_in
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 10]],
            ])->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm");

        $this->assertEquals(10, (float) $product->fresh()->current_stock);

        // Apply correction
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, -3));

        // Original transaction is unchanged
        $original = StockTransaction::find($txId);
        $this->assertSame(StockTransaction::TYPE_IN, $original->type);
        $this->assertSame(StockTransaction::STATUS_CONFIRMED, $original->status);

        // Correct final stock
        $this->assertEquals(7, (float) $product->fresh()->current_stock);

        // Two transactions, two movements
        $this->assertDatabaseCount('stock_transactions', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    // ── 10. Rollback jika salah satu item gagal ───────────────────────────

    public function test_rollback_jika_salah_satu_item_gagal(): void
    {
        $user = $this->gudang();
        $p1 = $this->productWithStock(10);
        $p2 = $this->productWithStock(5); // second item will fail (quantity -20)

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', [
                'transaction_date' => now()->toDateString(),
                'reason' => 'Test rollback koreksi gagal',
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 3],
                    ['product_id' => $p2->id, 'quantity' => -20], // will cause negative stock
                ],
            ])
            ->assertStatus(422);

        // Both products must remain unchanged
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(5, (float) $p2->fresh()->current_stock);
        $this->assertDatabaseCount('stock_transactions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 11. Detail koreksi tersedia ───────────────────────────────────────

    public function test_detail_koreksi_tersedia(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(10);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', $this->correctionPayload($product->id, -2, [
                'reason' => 'Pengecekan ulang fisik',
            ]))
            ->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/stock-corrections/{$txId}")
            ->assertOk()
            ->assertJsonPath('transaction.id', $txId)
            ->assertJsonPath('transaction.type', StockTransaction::TYPE_CORRECTION)
            ->assertJsonPath('transaction.status', StockTransaction::STATUS_CONFIRMED);
    }
}
