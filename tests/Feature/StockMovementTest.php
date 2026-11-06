<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock Movement History API — 12 scenarios.
 *
 * Routes under test:
 *   GET /api/v1/stock-movements
 *   GET /api/v1/stock-movements/{id}
 */
class StockMovementTest extends TestCase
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

    /** Confirm a stock_in and return the created movement. */
    private function createStockInMovement(User $user, Product $product, float $qty = 10): StockMovement
    {
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            ])->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm");

        return StockMovement::first();
    }

    private function createStockOutMovement(User $user, Product $product, float $qty = 5): StockMovement
    {
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            ])->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm");

        return StockMovement::first();
    }

    private function createOpnameMovement(User $user, Product $product, float $physicalStock): StockMovement
    {
        $opnameId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [
                'opname_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'physical_stock' => $physicalStock]],
            ])->json('data.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opnameId}/confirm");

        return StockMovement::first();
    }

    // ── 1. Riwayat menampilkan pergerakan barang masuk ────────────────────

    public function test_riwayat_menampilkan_pergerakan_barang_masuk(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);
        $this->createStockInMovement($user, $product, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', StockTransaction::TYPE_IN)
            ->assertJsonPath('data.0.quantity', '10.000')
            ->assertJsonPath('data.0.stock_before', '0.000')
            ->assertJsonPath('data.0.stock_after', '10.000');

        // Includes product, performer, and source
        $this->assertNotNull($response->json('data.0.product.id'));
        $this->assertNotNull($response->json('data.0.performed_by.id'));
        $this->assertNotNull($response->json('data.0.source.transaction_number'));
    }

    // ── 2. Riwayat menampilkan pergerakan barang keluar ───────────────────

    public function test_riwayat_menampilkan_pergerakan_barang_keluar(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(20);
        $this->createStockOutMovement($user, $product, 8);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', StockTransaction::TYPE_OUT)
            ->assertJsonPath('data.0.quantity', '-8.000')
            ->assertJsonPath('data.0.stock_before', '20.000')
            ->assertJsonPath('data.0.stock_after', '12.000');
    }

    // ── 3. Riwayat menampilkan penyesuaian stock opname ──────────────────

    public function test_riwayat_menampilkan_penyesuaian_stock_opname(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(10);
        $this->createOpnameMovement($user, $product, 7); // diff = -3

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', StockTransaction::TYPE_OPNAME)
            ->assertJsonPath('data.0.quantity', '-3.000');
    }

    // ── 4. Filter berdasarkan product_id ──────────────────────────────────

    public function test_filter_berdasarkan_product_id(): void
    {
        $user = $this->gudang();
        $p1 = $this->productWithStock(0);
        $p2 = $this->productWithStock(0);

        $this->createStockInMovement($user, $p1, 5);
        $this->createStockInMovement($user, $p2, 10);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/stock-movements?product_id={$p1->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $p1->id);
    }

    // ── 5. Filter berdasarkan movement_type ───────────────────────────────

    public function test_filter_berdasarkan_movement_type(): void
    {
        $user = $this->gudang();
        $p1 = $this->productWithStock(0);
        $p2 = $this->productWithStock(20);

        $this->createStockInMovement($user, $p1, 10);
        $this->createStockOutMovement($user, $p2, 5);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements?movement_type=stock_in')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', StockTransaction::TYPE_IN);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements?movement_type=stock_out')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', StockTransaction::TYPE_OUT);
    }

    // ── 6. Filter berdasarkan user_id ─────────────────────────────────────

    public function test_filter_berdasarkan_user_id(): void
    {
        $user1 = $this->gudang();
        $user2 = $this->gudang();
        $product = $this->productWithStock(0);

        // user1 creates and confirms
        $this->createStockInMovement($user1, $product, 5);

        // user2 creates another (both confirm — movement user = confirmer)
        $p2 = $this->productWithStock(0);
        $this->createStockInMovement($user2, $p2, 8);

        $this->actingAs($user1, 'sanctum')
            ->getJson("/api/v1/stock-movements?user_id={$user1->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ── 7. Filter berdasarkan rentang tanggal ─────────────────────────────

    public function test_filter_berdasarkan_rentang_tanggal(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);
        $this->createStockInMovement($user, $product, 10);

        $today = now()->toDateString();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/stock-movements?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Future date range should return nothing
        $future = now()->addDays(10)->toDateString();
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/stock-movements?date_from={$future}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ── 8. Pagination ─────────────────────────────────────────────────────

    public function test_pagination_bekerja_dan_dibatasi(): void
    {
        $user = $this->gudang();

        // Create 5 movements
        for ($i = 0; $i < 5; $i++) {
            $p = $this->productWithStock(0);
            $this->createStockInMovement($user, $p, 1);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements?per_page=3')
            ->assertOk();

        $this->assertCount(3, $response->json('data'));
        $this->assertSame(5, $response->json('meta.total'));
    }

    // ── 9. Detail movement (show) ─────────────────────────────────────────

    public function test_detail_movement_tersedia(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);
        $movement = $this->createStockInMovement($user, $product, 15);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/stock-movements/{$movement->id}")
            ->assertOk()
            ->assertJsonPath('movement.id', $movement->id)
            ->assertJsonPath('movement.movement_type', StockTransaction::TYPE_IN);
    }

    // ── 10. Penolakan akses tanpa token ───────────────────────────────────

    public function test_akses_tanpa_token_ditolak(): void
    {
        $this->getJson('/api/v1/stock-movements')->assertStatus(401);
    }

    // ── 11. admin_kasir tidak bisa akses ──────────────────────────────────

    public function test_admin_kasir_tidak_bisa_akses_riwayat(): void
    {
        $this->actingAs($this->kasir(), 'sanctum')
            ->getJson('/api/v1/stock-movements')
            ->assertStatus(403);
    }

    // ── 12. Penolakan perubahan dan penghapusan movement ──────────────────

    public function test_movement_tidak_bisa_diubah_atau_dihapus(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);
        $movement = $this->createStockInMovement($user, $product, 10);

        // No PUT route → 405 Method Not Allowed
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/stock-movements/{$movement->id}", ['quantity' => 999])
            ->assertStatus(405);

        // No DELETE route → 405
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/stock-movements/{$movement->id}")
            ->assertStatus(405);
    }
}
