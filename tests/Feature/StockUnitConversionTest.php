<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\StockTransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * StockService — multi-unit conversion integration tests (16 scenarios).
 *
 * All stock mutations still go through the existing stock-in / stock-out
 * API endpoints. The only new field is items.*.unit_id.
 *
 * INVARIANTS verified:
 *   - stock_before / stock_after   → always in base unit
 *   - quantity on item             → amount in the user-chosen unit
 *   - quantity_base                → quantity × conversion_factor (base unit)
 *   - conversion_factor_snapshot   → frozen at confirmation time
 *   - unit_name_snapshot           → frozen at confirmation time
 *   - legacy requests (no unit_id) → behave identically to pre-multi-unit code
 */
class StockUnitConversionTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────

    private function gudang(): User
    {
        return User::factory()->adminGudang()->create();
    }

    private function product(float $stock = 0, array $overrides = []): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(array_merge(['unit' => 'keping'], $overrides));
        if ($stock > 0) {
            $p->getConnection()->table('products')
                ->where('id', $p->id)->update(['current_stock' => $stock]);
        }

        return $p->fresh();
    }

    /** Create the two units for keramik: keping (base) + dus (factor 4). */
    private function keramikUnits(Product $product): array
    {
        $base = ProductUnit::create([
            'product_id' => $product->id,
            'name' => 'keping',
            'conversion_factor' => '1.000000',
            'is_base_unit' => true,
            'selling_price' => 15000,
            'purchase_price' => 10000,
            'is_active' => true,
        ]);

        $dus = ProductUnit::create([
            'product_id' => $product->id,
            'name' => 'dus',
            'conversion_factor' => '4.000000',
            'is_base_unit' => false,
            'selling_price' => 55000,
            'purchase_price' => 38000,
            'is_active' => true,
        ]);

        return [$base, $dus];
    }

    private function stockInPayload(int $productId, float $qty, ?int $unitId = null, ?float $price = null): array
    {
        $item = ['product_id' => $productId, 'quantity' => $qty];
        if ($unitId !== null) {
            $item['unit_id'] = $unitId;
        }
        if ($price !== null) {
            $item['purchase_price'] = $price;
        }

        return ['transaction_date' => now()->toDateString(), 'items' => [$item]];
    }

    private function stockOutPayload(int $productId, float $qty, ?int $unitId = null): array
    {
        $item = ['product_id' => $productId, 'quantity' => $qty];
        if ($unitId !== null) {
            $item['unit_id'] = $unitId;
        }

        return ['transaction_date' => now()->toDateString(), 'items' => [$item]];
    }

    private function confirmTx(User $user, int $txId): void
    {
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm")
            ->assertStatus(200);
    }

    // ── 1. Stock-in multi-unit: 5 dus → stok +20 keping ──────────────────

    public function test_stock_in_dus_menambah_stok_dalam_satuan_dasar(): void
    {
        $user = $this->gudang();
        $product = $this->product(100); // 100 keping awal
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 5, $dus->id, 38000))
            ->assertStatus(201)
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        // 100 + (5 × 4) = 120
        $this->assertEquals(120, (float) $product->fresh()->current_stock);
    }

    // ── 2. quantity_base tersimpan benar di StockTransactionItem ─────────

    public function test_quantity_base_tersimpan_benar_di_item(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 5, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $item = StockTransactionItem::where('stock_transaction_id', $txId)->first();

        $this->assertEquals('5.000', $item->quantity);              // user-chosen unit
        $this->assertEquals('20.000', $item->quantity_base);        // base unit
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
        $this->assertSame('dus', $item->unit_name_snapshot);
    }

    // ── 3. conversion_factor_snapshot tersimpan → perubahan faktor tidak ubah riwayat ──

    public function test_conversion_factor_snapshot_tidak_berubah_saat_faktor_diubah(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 3, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        // Ubah faktor konversi dus dari 4 → 5
        $dus->update(['conversion_factor' => '5.000000']);

        // Riwayat item harus tetap pakai snapshot 4, bukan 5
        $item = StockTransactionItem::where('stock_transaction_id', $txId)->first();
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
        $this->assertEquals('12.000', $item->quantity_base); // 3 × 4 = 12, bukan 15
    }

    // ── 4. unit_name_snapshot tersimpan benar di StockMovement ───────────

    public function test_unit_name_snapshot_tersimpan_di_stock_movement(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 2, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $movement = StockMovement::first();
        $this->assertSame('dus', $movement->unit_name_snapshot);
        $this->assertEquals('8.000', $movement->quantity_base);  // 2 × 4
        $this->assertEquals($dus->id, $movement->unit_id);
    }

    // ── 5. Stock-out multi-unit: 2 dus → stok -8 keping ─────────────────

    public function test_stock_out_dus_mengurangi_stok_dalam_satuan_dasar(): void
    {
        $user = $this->gudang();
        $product = $this->product(50); // 50 keping
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', $this->stockOutPayload($product->id, 2, $dus->id))
            ->assertStatus(201)
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        // 50 - (2 × 4) = 42
        $this->assertEquals(42, (float) $product->fresh()->current_stock);
    }

    // ── 6. Stok tidak mencukupi saat konversi (3 dus = 12, stok hanya 10) ──

    public function test_stok_tidak_mencukupi_saat_konversi_ditolak(): void
    {
        $user = $this->gudang();
        $product = $this->product(10); // 10 keping
        [, $dus] = $this->keramikUnits($product);

        // Minta 3 dus = 12 keping, stok hanya 10
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', $this->stockOutPayload($product->id, 3, $dus->id))
            ->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'tidak mencukupi'));

        $this->assertEquals(10, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 7. Legacy request tanpa unit_id — backward compatibility ─────────

    public function test_legacy_request_tanpa_unit_id_behavior_identik(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);

        // No unit_id sent — same as pre-multi-unit code
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 15))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $this->assertEquals(15, (float) $product->fresh()->current_stock);

        $item = StockTransactionItem::first();
        $this->assertNull($item->unit_id);
        $this->assertNull($item->unit_name_snapshot);
        // quantity_base is populated even for legacy rows: factor = 1, so quantity_base = quantity
        $this->assertEquals('15.000', $item->quantity_base);

        $movement = StockMovement::first();
        $this->assertNull($movement->unit_id);
        $this->assertNull($movement->unit_name_snapshot);
        // quantity_base mirrors quantity for base-unit rows
        $this->assertEquals('15.000', $movement->quantity_base);
    }

    // ── 8. Unit nonaktif ditolak saat buat draft ──────────────────────────

    public function test_unit_nonaktif_ditolak_saat_buat_draft(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);
        $dus->update(['is_active' => false]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 5, $dus->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.unit_id']);
    }

    // ── 9. Unit milik produk lain ditolak (IDOR) ──────────────────────────

    public function test_unit_milik_produk_lain_ditolak(): void
    {
        $user = $this->gudang();
        $product1 = $this->product(0);
        $product2 = $this->product(0);
        [, $dusProd1] = $this->keramikUnits($product1);
        $this->keramikUnits($product2); // product2 has its own units

        // Try to use product1's unit on product2's item
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product2->id, 5, $dusProd1->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.unit_id']);
    }

    // ── 10. stock_before dan stock_after selalu dalam satuan dasar ────────

    public function test_stock_before_stock_after_selalu_satuan_dasar(): void
    {
        $user = $this->gudang();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', $this->stockOutPayload($product->id, 3, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        // 3 dus × 4 = 12 keping keluar
        $item = StockTransactionItem::where('stock_transaction_id', $txId)->first();
        $this->assertEquals(100, (float) $item->stock_before); // base unit
        $this->assertEquals(88, (float) $item->stock_after);   // base unit

        $movement = StockMovement::first();
        $this->assertEquals(100, (float) $movement->stock_before);
        $this->assertEquals(88, (float) $movement->stock_after);
        $this->assertEquals(-12, (float) $movement->quantity); // signed, base unit
    }

    // ── 11. Decimal pecahan: 0.5 dus × 4 = 2.000 keping ─────────────────

    public function test_decimal_pecahan_dikonversi_dengan_benar(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 0.5, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $this->assertEquals(2, (float) $product->fresh()->current_stock);

        $item = StockTransactionItem::first();
        $this->assertEquals('0.500', $item->quantity);
        $this->assertEquals('2.000', $item->quantity_base); // bcmul(0.5, 4, 3) = 2.000
    }

    // ── 12. Faktor diubah setelah transaksi — cancel tetap pakai base ─────

    public function test_faktor_diubah_setelah_transaksi_stok_tetap_konsisten(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        // Stock-in 5 dus × 4 = 20 keping
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 5, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);
        $this->assertEquals(20, (float) $product->fresh()->current_stock);

        // Faktor diubah ke 5 setelah konfirmasi
        $dus->update(['conversion_factor' => '5.000000']);

        // Snapshot lama tidak berubah
        $item = StockTransactionItem::first();
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
        $this->assertEquals('20.000', $item->quantity_base);

        // Stok masih 20, bukan 25
        $this->assertEquals(20, (float) $product->fresh()->current_stock);
    }

    // ── 13. Response API menyertakan quantity_base dan unit_name_snapshot ──

    public function test_response_api_menyertakan_snapshot_fields(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 3, $dus->id))
            ->json('transaction.id');

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm")
            ->assertOk()
            ->assertJsonPath('transaction.items.0.quantity', '3.000')
            ->assertJsonPath('transaction.items.0.quantity_base', '12.000')
            ->assertJsonPath('transaction.items.0.unit_name_snapshot', 'dus')
            ->assertJsonPath('transaction.items.0.conversion_factor_snapshot', '4.000000');

        $this->assertNotNull($response->json('transaction.items.0.quantity_base'));
    }

    // ── 14. Stock correction tidak terpengaruh unit (tetap satuan dasar) ──

    public function test_stock_correction_tetap_satuan_dasar(): void
    {
        $user = $this->gudang();
        $product = $this->product(20);
        $this->keramikUnits($product); // has units, but correction ignores them

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-corrections', [
                'transaction_date' => now()->toDateString(),
                'reason' => 'Test correction satuan dasar',
                'items' => [['product_id' => $product->id, 'quantity' => -5]],
            ])
            ->assertStatus(201);

        $this->assertEquals(15, (float) $product->fresh()->current_stock);

        // Correction item should have NULL unit_id
        $item = StockTransactionItem::first();
        $this->assertNull($item->unit_id);
        $this->assertNull($item->unit_name_snapshot);
    }

    // ── 15. Rollback jika salah satu item konversi gagal ─────────────────

    public function test_rollback_jika_item_konversi_gagal(): void
    {
        $user = $this->gudang();
        $product1 = $this->product(100);
        $product2 = $this->product(10); // stok hanya 10

        [, $dusProd1] = $this->keramikUnits($product1);
        [, $dusProd2] = $this->keramikUnits($product2);

        // item 1: 2 dus × 4 = 8 keping (OK dari 100)
        // item 2: 3 dus × 4 = 12 keping (GAGAL dari 10)
        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', [
                'transaction_date' => now()->toDateString(),
                'items' => [
                    ['product_id' => $product1->id, 'quantity' => 2, 'unit_id' => $dusProd1->id],
                    ['product_id' => $product2->id, 'quantity' => 3, 'unit_id' => $dusProd2->id],
                ],
            ])
            ->json('transaction.id');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-transactions/{$txId}/confirm")
            ->assertStatus(422);

        // Kedua produk tidak berubah
        $this->assertEquals(100, (float) $product1->fresh()->current_stock);
        $this->assertEquals(10, (float) $product2->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 16. StockMovement filter movement_type=stock_in tetap bekerja ─────

    public function test_stock_movement_filter_tetap_bekerja_dengan_multi_unit(): void
    {
        $user = $this->gudang();
        $product = $this->product(0);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', $this->stockInPayload($product->id, 5, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/stock-movements?movement_type=stock_in')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', 'stock_in')
            ->assertJsonPath('data.0.quantity_base', '20.000')
            ->assertJsonPath('data.0.unit_name_snapshot', 'dus');
    }

    // ── 17. G4 fix: stock-out report menyertakan conversion_factor_snapshot ─

    public function test_laporan_stok_keluar_menyertakan_conversion_factor_snapshot(): void
    {
        $user = $this->gudang();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $txId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-out', $this->stockOutPayload($product->id, 3, $dus->id))
            ->json('transaction.id');

        $this->confirmTx($user, $txId);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-out')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Field yang ditambahkan oleh G4 fix
        $this->assertSame('dus', $response->json('data.0.unit_name_snapshot'));
        $this->assertEquals('12.000', $response->json('data.0.quantity_base')); // 3 × 4
        $this->assertEquals('4.000000', $response->json('data.0.conversion_factor_snapshot'));

        // Field lama tetap ada
        $this->assertEquals('3.000', $response->json('data.0.quantity'));
    }
}
