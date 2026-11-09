<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dashboard API — tests for GET /api/v1/dashboard.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private function gudang(): User
    {
        return User::factory()->adminGudang()->create();
    }

    private function kasir(): User
    {
        return User::factory()->adminKasir()->create();
    }

    private function productWithStock(float $stock, float $minStock = 0): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(['min_stock' => $minStock]);
        $p->getConnection()->table('products')->where('id', $p->id)->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    private function confirmStockIn(User $user, Product $product, float $qty): void
    {
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            ])->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm");
    }

    private function confirmStockOut(User $user, Product $product, float $qty): void
    {
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            ])->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm");
    }

    // ── 1. Dashboard menghitung jumlah produk aktif dengan benar ─────────

    public function test_dashboard_menghitung_jumlah_produk_aktif(): void
    {
        $this->productWithStock(10);
        $this->productWithStock(5);
        Product::factory()->inactive()->create();

        $response = $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertEquals(2, $response->json('total_active_products'));
    }

    // ── 2. Stok low dan out of stock tidak tumpang tindih ─────────────────

    public function test_low_stock_dan_out_of_stock_tidak_tumpang_tindih(): void
    {
        // out_of_stock: current_stock = 0
        $this->productWithStock(0, 5);
        $this->productWithStock(0, 5);

        // low_stock: 0 < current_stock <= min_stock
        $this->productWithStock(3, 5);
        $this->productWithStock(5, 5);

        // normal: current_stock > min_stock
        $this->productWithStock(10, 5);

        $response = $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertEquals(2, $response->json('total_out_of_stock'));
        $this->assertEquals(2, $response->json('total_low_stock'));
        // 2 + 2 = 4, tidak ada produk yang dihitung dua kali
    }

    // ── 3. Draft transaksi tidak dihitung ────────────────────────────────

    public function test_draft_transaksi_tidak_dihitung_sebagai_pergerakan(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);

        // Buat draft stock_in (tidak dikonfirmasi)
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'quantity' => 100]],
            ])->assertStatus(201);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        // Stok masuk harus 0 karena transaksi masih draft
        $this->assertEquals(0, (float) $response->json('total_stock_in_this_month'));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 4. Transaksi confirmed dihitung ──────────────────────────────────

    public function test_transaksi_confirmed_dihitung_sebagai_pergerakan(): void
    {
        $user = $this->gudang();
        $product = $this->productWithStock(0);

        $this->confirmStockIn($user, $product, 50);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertEquals(50, (float) $response->json('total_stock_in_this_month'));
    }

    // ── 5. Recent activities menampilkan 10 terbaru ───────────────────────

    public function test_recent_activities_maksimal_10(): void
    {
        $user = $this->gudang();

        for ($i = 0; $i < 15; $i++) {
            $p = $this->productWithStock(0);
            $this->confirmStockIn($user, $p, 1);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertCount(10, $response->json('recent_activities'));
    }

    // ── 6. Total kategori dihitung dengan benar ──────────────────────────

    public function test_total_kategori_dihitung(): void
    {
        Category::factory()->count(3)->create();

        $response = $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertEquals(3, $response->json('total_categories'));
    }

    // ── 7. User tanpa autentikasi ditolak ─────────────────────────────────

    public function test_tanpa_autentikasi_ditolak(): void
    {
        $this->getJson('/api/v1/dashboard')->assertStatus(401);
    }

    // ── 8. admin_kasir ditolak ───────────────────────────────────────────

    public function test_admin_kasir_ditolak(): void
    {
        $this->actingAs($this->kasir(), 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    // ── 9. Stock in dan out dihitung terpisah ─────────────────────────────

    public function test_stock_in_dan_out_dihitung_terpisah(): void
    {
        $user = $this->gudang();
        $p1 = $this->productWithStock(0);
        $p2 = $this->productWithStock(30);

        $this->confirmStockIn($user, $p1, 20);
        $this->confirmStockOut($user, $p2, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertEquals(20, (float) $response->json('total_stock_in_this_month'));
        $this->assertEquals(10, (float) $response->json('total_stock_out_this_month'));
    }

    // ── 10. Response menyertakan informasi periode ────────────────────────

    public function test_response_menyertakan_periode(): void
    {
        $response = $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertNotNull($response->json('period.from'));
        $this->assertNotNull($response->json('period.to'));
        $this->assertNotNull($response->json('period.description'));
        $this->assertNotNull($response->json('generated_at'));
    }
}
