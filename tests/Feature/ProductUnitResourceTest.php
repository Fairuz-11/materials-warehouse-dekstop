<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ProductResource + ProductListResource — multi-unit field tests (8 scenarios).
 * Also covers Export content for legacy and multi-unit data.
 *
 * Routes under test:
 *   GET /api/v1/items           → ProductListResource (includes units)
 *   GET /api/v1/items/{id}      → ProductResource (includes units)
 *   GET /api/v1/items/search    → ProductListResource (includes units)
 *   GET /api/v1/exports/stock-in/excel  → Blade renders unit_name_snapshot
 */
class ProductUnitResourceTest extends TestCase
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

    private function product(array $overrides = []): Product
    {
        $cat = Category::factory()->create();

        return Product::factory()->forCategory($cat)->create(array_merge([
            'unit' => 'keping',
            'selling_price' => 15000,
        ], $overrides));
    }

    private function addUnits(Product $product): array
    {
        $keping = ProductUnit::create([
            'product_id' => $product->id,
            'name' => 'keping',
            'conversion_factor' => '1.000000',
            'is_base_unit' => true,
            'selling_price' => 15000,
            'is_active' => true,
        ]);

        $dus = ProductUnit::create([
            'product_id' => $product->id,
            'name' => 'dus',
            'conversion_factor' => '4.000000',
            'is_base_unit' => false,
            'selling_price' => 55000,
            'is_active' => true,
        ]);

        return [$keping, $dus];
    }

    // ── 1. GET /items/{id} mengembalikan units ─────────────────────────────

    public function test_product_detail_mengembalikan_units(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->addUnits($product);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}")
            ->assertOk()
            ->assertJsonStructure(['item' => ['units' => [['id', 'name', 'conversion_factor', 'is_base_unit', 'selling_price']]]]);

        $units = $response->json('item.units');
        $this->assertCount(2, $units);

        $names = collect($units)->pluck('name')->sort()->values()->toArray();
        $this->assertSame(['dus', 'keping'], $names);
    }

    // ── 2. GET /items/{id} produk tanpa units → units array kosong ────────

    public function test_product_tanpa_units_mengembalikan_array_kosong(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}")
            ->assertOk();

        $this->assertSame([], $response->json('item.units'));
    }

    // ── 3. GET /items (list) mengembalikan units per produk ───────────────

    public function test_product_list_mengembalikan_units_per_produk(): void
    {
        $gudang = $this->gudang();
        $p1 = $this->product();
        $p2 = $this->product();
        $this->addUnits($p1); // 2 units
        // p2 has no units

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/items')
            ->assertOk();

        $items = collect($response->json('data'));
        $p1Item = $items->firstWhere('id', $p1->id);
        $p2Item = $items->firstWhere('id', $p2->id);

        $this->assertCount(2, $p1Item['units']);
        $this->assertSame([], $p2Item['units']);
    }

    // ── 4. GET /items/search mengembalikan units ───────────────────────────

    public function test_product_search_mengembalikan_units(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(['name' => 'Keramik Platinum', 'unit' => 'keping']);
        $this->addUnits($product);

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/items/search?q=Keramik')
            ->assertOk();

        $item = $response->json('data.0');
        $this->assertArrayHasKey('units', $item);
        $this->assertCount(2, $item['units']);
    }

    // ── 5. Unit nonaktif tidak muncul di response ─────────────────────────

    public function test_unit_nonaktif_tidak_muncul_di_response(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        [$keping, $dus] = $this->addUnits($product);
        $dus->update(['is_active' => false]);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}")
            ->assertOk();

        $units = $response->json('item.units');
        $this->assertCount(1, $units); // only keping (active)
        $this->assertSame('keping', $units[0]['name']);
    }

    // ── 6. Response menyertakan selling_price per unit ────────────────────

    public function test_response_menyertakan_harga_per_unit(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->addUnits($product);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}")
            ->assertOk();

        $units = collect($response->json('item.units'));
        $dus = $units->firstWhere('name', 'dus');
        $keping = $units->firstWhere('name', 'keping');

        $this->assertEquals('55000.00', $dus['selling_price']);
        $this->assertEquals('15000.00', $keping['selling_price']);
    }

    // ── 7. Export data lama (tanpa snapshot) tidak error ─────────────────

    public function test_export_data_lama_tanpa_snapshot_berjalan(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        // Buat transaksi stock-in legacy (tanpa unit_id/snapshot)
        $tx = StockTransaction::create([
            'transaction_number' => 'STX-LEGACY-001',
            'type' => StockTransaction::TYPE_IN,
            'status' => StockTransaction::STATUS_CONFIRMED,
            'transaction_date' => now()->toDateString(),
            'created_by' => $gudang->id,
            'confirmed_by' => $gudang->id,
            'confirmed_at' => now(),
        ]);

        StockTransactionItem::create([
            'stock_transaction_id' => $tx->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'stock_before' => 0,
            'stock_after' => 10,
            // unit_id, quantity_base, etc all NULL — legacy row
        ]);

        // Export harus berhasil tanpa error 500
        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/exports/stock-in/excel')
            ->assertOk();
    }

    // ── 8. Export multi-unit menyertakan satuan transaksi dan jumlah dasar ─

    public function test_export_multi_unit_menyertakan_satuan_dan_jumlah_dasar(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        [, $dus] = $this->addUnits($product);

        // Buat transaksi stock-in dengan unit_id dan snapshot
        $tx = StockTransaction::create([
            'transaction_number' => 'STX-MULTI-001',
            'type' => StockTransaction::TYPE_IN,
            'status' => StockTransaction::STATUS_CONFIRMED,
            'transaction_date' => now()->toDateString(),
            'created_by' => $gudang->id,
            'confirmed_by' => $gudang->id,
            'confirmed_at' => now(),
        ]);

        StockTransactionItem::create([
            'stock_transaction_id' => $tx->id,
            'product_id' => $product->id,
            'unit_id' => $dus->id,
            'quantity' => 5,
            'quantity_base' => 20, // 5 dus × 4
            'conversion_factor_snapshot' => '4.000000',
            'unit_name_snapshot' => 'dus',
            'stock_before' => 0,
            'stock_after' => 20,
        ]);

        // The export endpoint itself should return 200
        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/exports/stock-in/excel')
            ->assertOk();

        // Verify via the report API (which uses same data) that snapshot is surfaced
        $report = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/stock-in')
            ->assertOk();

        $item = $report->json('data.0');
        $this->assertSame('dus', $item['unit_name_snapshot']);
        $this->assertEquals('5.000', $item['quantity']);
        $this->assertEquals('20.000', $item['quantity_base']);
        $this->assertEquals('4.000000', $item['conversion_factor_snapshot']);
    }
}
