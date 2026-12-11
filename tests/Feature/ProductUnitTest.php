<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ProductUnit CRUD API — 24 scenarios.
 *
 * Routes under test:
 *   GET    /api/v1/items/{item}/units
 *   POST   /api/v1/items/{item}/units
 *   PUT    /api/v1/items/{item}/units/{unit}
 *   DELETE /api/v1/items/{item}/units/{unit}
 */
class ProductUnitTest extends TestCase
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
            'purchase_price' => 10000,
        ], $overrides));
    }

    private function baseUnit(Product $product, array $overrides = []): ProductUnit
    {
        return ProductUnit::create(array_merge([
            'product_id' => $product->id,
            'name' => $product->unit,
            'conversion_factor' => '1.000000',
            'is_base_unit' => true,
            'selling_price' => $product->selling_price,
            'purchase_price' => $product->purchase_price,
            'is_active' => true,
        ], $overrides));
    }

    private function altUnit(Product $product, array $overrides = []): ProductUnit
    {
        return ProductUnit::create(array_merge([
            'product_id' => $product->id,
            'name' => 'dus',
            'conversion_factor' => '4.000000',
            'is_base_unit' => false,
            'selling_price' => 55000,
            'purchase_price' => 40000,
            'is_active' => true,
        ], $overrides));
    }

    // ── 1. Daftar satuan — admin_gudang ───────────────────────────────────

    public function test_admin_gudang_dapat_melihat_daftar_satuan(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->baseUnit($product);
        $this->altUnit($product);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}/units")
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'conversion_factor', 'is_base_unit', 'selling_price']]]);

        $this->assertCount(2, $response->json('data'));
    }

    // ── 2. Daftar satuan — admin_kasir ────────────────────────────────────

    public function test_admin_kasir_dapat_melihat_daftar_satuan(): void
    {
        $kasir = $this->kasir();
        $product = $this->product();
        $this->baseUnit($product);

        $this->actingAs($kasir, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}/units")
            ->assertOk();
    }

    // ── 3. Tanpa auth ditolak ─────────────────────────────────────────────

    public function test_tanpa_auth_ditolak(): void
    {
        $product = $this->product();

        $this->getJson("/api/v1/items/{$product->id}/units")->assertStatus(401);
        $this->postJson("/api/v1/items/{$product->id}/units", [])->assertStatus(401);
    }

    // ── 4. Tambah satuan dasar berhasil ───────────────────────────────────

    public function test_tambah_satuan_dasar_berhasil(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        $response = $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping',
                'conversion_factor' => 1,
                'is_base_unit' => true,
                'selling_price' => 15000,
            ])
            ->assertStatus(201)
            ->assertJsonPath('unit.is_base_unit', true)
            ->assertJsonPath('unit.conversion_factor', '1.000000');

        $this->assertDatabaseHas('product_units', [
            'product_id' => $product->id,
            'name' => 'keping',
            'is_base_unit' => true,
        ]);
    }

    // ── 5. Tambah satuan alternatif berhasil ──────────────────────────────

    public function test_tambah_satuan_alternatif_berhasil(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'dus',
                'conversion_factor' => 4,
                'is_base_unit' => false,
                'selling_price' => 55000,
            ])
            ->assertStatus(201)
            ->assertJsonPath('unit.name', 'dus')
            ->assertJsonPath('unit.conversion_factor', '4.000000');
    }

    // ── 6. Satuan dasar harus factor = 1 ──────────────────────────────────

    public function test_satuan_dasar_dengan_faktor_bukan_1_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping',
                'conversion_factor' => 4,
                'is_base_unit' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['conversion_factor']);
    }

    // ── 7. Faktor konversi nol ditolak ────────────────────────────────────

    public function test_faktor_konversi_nol_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping',
                'conversion_factor' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['conversion_factor']);
    }

    // ── 8. Faktor konversi negatif ditolak ────────────────────────────────

    public function test_faktor_konversi_negatif_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping',
                'conversion_factor' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['conversion_factor']);
    }

    // ── 9. Duplikasi nama satuan dalam produk yang sama ditolak ───────────

    public function test_duplikasi_nama_satuan_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping', // already exists
                'conversion_factor' => 1,
                'is_base_unit' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    // ── 10. Nama satuan boleh sama di produk berbeda ───────────────────────

    public function test_nama_satuan_sama_di_produk_lain_diizinkan(): void
    {
        $gudang = $this->gudang();
        $p1 = $this->product();
        $p2 = $this->product();
        $this->baseUnit($p1);

        // "keping" on p2 should be allowed
        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$p2->id}/units", [
                'name' => 'keping',
                'conversion_factor' => 1,
                'is_base_unit' => true,
            ])
            ->assertStatus(201);
    }

    // ── 11. Tambah satuan base baru otomatis demote satuan base lama ───────

    public function test_tambah_satuan_dasar_baru_demote_lama(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $oldBase = $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping2',
                'conversion_factor' => 1,
                'is_base_unit' => true,
            ])
            ->assertStatus(201);

        // Old base unit should now be demoted
        $this->assertDatabaseHas('product_units', [
            'id' => $oldBase->id,
            'is_base_unit' => false,
        ]);
    }

    // ── 12. Update satuan berhasil ────────────────────────────────────────

    public function test_update_satuan_berhasil(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $base = $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->putJson("/api/v1/items/{$product->id}/units/{$base->id}", [
                'selling_price' => 20000,
            ])
            ->assertOk()
            ->assertJsonPath('unit.selling_price', '20000.00');
    }

    // ── 13. Update conversion_factor satuan dasar ke non-1 ditolak ────────

    public function test_update_faktor_satuan_dasar_ke_bukan_1_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $base = $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->putJson("/api/v1/items/{$product->id}/units/{$base->id}", [
                'conversion_factor' => 4,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['conversion_factor']);
    }

    // ── 14. Hapus satuan non-dasar yang tidak terpakai berhasil ───────────

    public function test_hapus_satuan_non_dasar_berhasil(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->baseUnit($product);
        $alt = $this->altUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->deleteJson("/api/v1/items/{$product->id}/units/{$alt->id}")
            ->assertOk();

        $this->assertDatabaseMissing('product_units', ['id' => $alt->id]);
    }

    // ── 15. Hapus satuan dasar ditolak ────────────────────────────────────

    public function test_hapus_satuan_dasar_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $base = $this->baseUnit($product);

        $this->actingAs($gudang, 'sanctum')
            ->deleteJson("/api/v1/items/{$product->id}/units/{$base->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'dasar'));
    }

    // ── 16. Hapus satuan dengan snapshot transaksi ditolak ────────────────

    public function test_hapus_satuan_dengan_snapshot_ditolak(): void
    {
        $gudang = $this->gudang();
        $product = $this->product();
        $this->baseUnit($product);
        $alt = $this->altUnit($product);

        // Simulate a snapshot reference in sale_items
        \DB::table('sales')->insert([
            'sale_number' => 'SALE-TEST-001',
            'cashier_id' => $gudang->id,
            'total_amount' => 110000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $saleId = \DB::getPdo()->lastInsertId();
        \DB::table('sale_items')->insert([
            'sale_id' => $saleId,
            'product_id' => $product->id,
            'unit_id' => $alt->id,          // snapshot reference
            'quantity' => 2,
            'quantity_base' => 8,
            'unit_price' => 55000,
            'subtotal' => 110000,
            'stock_before' => 20,
            'stock_after' => 12,
        ]);

        $this->actingAs($gudang, 'sanctum')
            ->deleteJson("/api/v1/items/{$product->id}/units/{$alt->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'transaksi'));
    }

    // ── 17. Satuan milik produk lain ditolak (IDOR prevention) ───────────

    public function test_satuan_milik_produk_lain_ditolak(): void
    {
        $gudang = $this->gudang();
        $p1 = $this->product();
        $p2 = $this->product();
        $unitOfP1 = $this->baseUnit($p1);

        // Try to update a unit of p1 via p2's route
        $this->actingAs($gudang, 'sanctum')
            ->putJson("/api/v1/items/{$p2->id}/units/{$unitOfP1->id}", [
                'selling_price' => 99999,
            ])
            ->assertStatus(404);

        // Try to delete a unit of p1 via p2's route
        $this->actingAs($gudang, 'sanctum')
            ->deleteJson("/api/v1/items/{$p2->id}/units/{$unitOfP1->id}")
            ->assertStatus(404);
    }

    // ── 18. admin_kasir tidak bisa POST ───────────────────────────────────

    public function test_kasir_tidak_bisa_tambah_satuan(): void
    {
        $kasir = $this->kasir();
        $product = $this->product();

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/items/{$product->id}/units", [
                'name' => 'keping',
                'conversion_factor' => 1,
                'is_base_unit' => true,
            ])
            ->assertStatus(403);
    }

    // ── 19. admin_kasir tidak bisa PUT ────────────────────────────────────

    public function test_kasir_tidak_bisa_update_satuan(): void
    {
        $kasir = $this->kasir();
        $gudang = $this->gudang();
        $product = $this->product();
        $base = $this->baseUnit($product);

        $this->actingAs($kasir, 'sanctum')
            ->putJson("/api/v1/items/{$product->id}/units/{$base->id}", [
                'selling_price' => 99999,
            ])
            ->assertStatus(403);
    }

    // ── 20. admin_kasir tidak bisa DELETE ─────────────────────────────────

    public function test_kasir_tidak_bisa_hapus_satuan(): void
    {
        $kasir = $this->kasir();
        $product = $this->product();
        $this->baseUnit($product);
        $alt = $this->altUnit($product);

        $this->actingAs($kasir, 'sanctum')
            ->deleteJson("/api/v1/items/{$product->id}/units/{$alt->id}")
            ->assertStatus(403);
    }

    // ── 21. Produk lama hanya punya products.unit (backfill seeder) ────────

    public function test_produk_lama_tanpa_product_units_mengembalikan_daftar_kosong(): void
    {
        $gudang = $this->gudang();
        // Create product without running seeder — no product_units rows
        $product = $this->product();

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/items/{$product->id}/units")
            ->assertOk();

        // No units yet — data array is empty
        $this->assertCount(0, $response->json('data'));
    }

    // ── 22. Backfill seeder menghasilkan satu satuan dasar per produk ──────

    public function test_backfill_seeder_menghasilkan_satuan_dasar(): void
    {
        $product = $this->product(['unit' => 'sak', 'selling_price' => 50000, 'purchase_price' => 40000]);

        // Run seeder manually for this product
        \Artisan::call('db:seed', ['--class' => 'ProductUnitBackfillSeeder', '--no-interaction' => true]);

        $unit = ProductUnit::where('product_id', $product->id)->where('is_base_unit', true)->first();

        $this->assertNotNull($unit);
        $this->assertSame('sak', $unit->name);
        $this->assertEquals('1.000000', $unit->conversion_factor);
        $this->assertEquals('50000.00', $unit->selling_price);
    }

    // ── 23. Seeder idempotent — tidak duplikasi jika dijalankan ulang ──────

    public function test_seeder_idempotent(): void
    {
        $product = $this->product(['unit' => 'keping']);
        $this->baseUnit($product); // already has a base unit

        \Artisan::call('db:seed', ['--class' => 'ProductUnitBackfillSeeder', '--no-interaction' => true]);

        $count = ProductUnit::where('product_id', $product->id)->where('is_base_unit', true)->count();
        $this->assertSame(1, $count);
    }

    // ── 24. Produk tidak ditemukan mengembalikan 404 ───────────────────────

    public function test_produk_tidak_ditemukan_404(): void
    {
        $gudang = $this->gudang();

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/items/99999/units')
            ->assertStatus(404);
    }
}
