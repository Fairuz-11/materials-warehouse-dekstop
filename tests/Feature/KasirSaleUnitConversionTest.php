<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kasir POS — multi-unit conversion integration tests (15 scenarios).
 *
 * INVARIANTS verified:
 *   - Stock deductions and restocks always in base unit
 *   - quantity on SaleItem = amount in the user-chosen unit
 *   - quantity_base = quantity × conversion_factor (BCMath)
 *   - Harga follows the selected unit, fallback to product price
 *   - Snapshots frozen at sale time — editing the unit later
 *     never changes history or cancel behaviour
 *   - Legacy requests (no unit_id) behave identically to before
 */
class KasirSaleUnitConversionTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────

    private function kasir(): User
    {
        return User::factory()->adminKasir()->create();
    }

    private function product(float $stock = 0, array $overrides = []): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(array_merge([
            'unit' => 'keping',
            'selling_price' => 15000,
            'purchase_price' => 10000,
        ], $overrides));
        if ($stock > 0) {
            $p->getConnection()->table('products')
                ->where('id', $p->id)->update(['current_stock' => $stock]);
        }

        return $p->fresh();
    }

    /** Keramik units: keping (base, 15k) + dus (factor 4, 55k). */
    private function keramikUnits(Product $product): array
    {
        $keping = ProductUnit::create([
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

        return [$keping, $dus];
    }

    private function salePayload(array $items, array $overrides = []): array
    {
        return array_merge([
            'items' => $items,
        ], $overrides);
    }

    private function makeSale(User $kasir, array $payload): int
    {
        return $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $payload)
            ->assertStatus(201)
            ->json('sale.id');
    }

    // ── 1. Jual 2 dus → stok berkurang 8 keping ───────────────────────────

    public function test_jual_dus_stok_berkurang_dalam_satuan_dasar(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100); // 100 keping
        [, $dus] = $this->keramikUnits($product);

        $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
        ]));

        // 100 - (2 × 4) = 92
        $this->assertEquals(92, (float) $product->fresh()->current_stock);
    }

    // ── 2. Harga dus 55.000 → subtotal 2 × 55.000 = 110.000 ────────────────

    public function test_harga_mengikuti_satuan_yang_dipilih(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
        ]));

        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertEquals('55000.00', $item->unit_price);
        $this->assertEquals('110000.00', $item->subtotal);

        $sale = Sale::find($saleId);
        $this->assertEquals('110000.00', $sale->total_amount);
    }

    // ── 3. quantity_base dan snapshot tersimpan benar ──────────────────────

    public function test_quantity_base_dan_snapshot_tersimpan_benar(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
        ]));

        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertEquals('2.000', $item->quantity);               // display unit
        $this->assertEquals('8.000', $item->quantity_base);          // base unit
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
        $this->assertSame('dus', $item->unit_name_snapshot);
        $this->assertEquals($dus->id, $item->unit_id);

        $movement = StockMovement::where('movement_type', 'sale')->first();
        $this->assertEquals('-8.000', $movement->quantity);          // signed base
        $this->assertEquals('8.000', $movement->quantity_base);
        $this->assertSame('dus', $movement->unit_name_snapshot);
    }

    // ── 4. Cancel jual 2 dus → stok kembali tepat 8 keping ────────────────

    public function test_cancel_mengembalikan_quantity_base_tersimpan(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
        ]));
        $this->assertEquals(92, (float) $product->fresh()->current_stock);

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();

        // 92 + 8 = 100 — restock from quantity_base, bukan quantity (2)
        $this->assertEquals(100, (float) $product->fresh()->current_stock);

        $void = StockMovement::where('movement_type', 'sale_void')->first();
        $this->assertEquals('8.000', $void->quantity);
        $this->assertEquals('8.000', $void->quantity_base);
    }

    // ── 5. Faktor diubah 4→5 setelah jual → cancel tetap kembalikan 8 ────

    public function test_cancel_setelah_faktor_diubah_tetap_kembalikan_snapshot(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
        ]));
        $this->assertEquals(92, (float) $product->fresh()->current_stock);

        // Ubah faktor dus 4 → 5 SETELAH transaksi
        $dus->update(['conversion_factor' => '5.000000']);

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();

        // 92 + 8 = 100 (dari quantity_base tersimpan), BUKAN 92 + 10
        $this->assertEquals(100, (float) $product->fresh()->current_stock);

        // Riwayat item tetap snapshot 4
        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
    }

    // ── 6. Faktor diubah → riwayat item tidak berubah ─────────────────────

    public function test_riwayat_item_tidak_berubah_saat_faktor_diubah(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 3, 'unit_id' => $dus->id],
        ]));

        $dus->update(['conversion_factor' => '6.000000', 'selling_price' => 70000]);

        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertEquals('12.000', $item->quantity_base);          // 3 × 4
        $this->assertEquals('4.000000', $item->conversion_factor_snapshot);
        $this->assertEquals('55000.00', $item->unit_price_snapshot);  // harga lama
    }

    // ── 7. Legacy tanpa unit_id → identik dengan perilaku lama ───────────

    public function test_legacy_tanpa_unit_id_identik_perilaku_lama(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(50); // tanpa product_units — produk lama

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 5],
        ]));

        $this->assertEquals(45, (float) $product->fresh()->current_stock);

        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertNull($item->unit_id);
        $this->assertNull($item->unit_name_snapshot);
        $this->assertEquals('15000.00', $item->unit_price); // harga produk

        // Cancel legacy juga benar — fallback ke quantity
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();
        $this->assertEquals(50, (float) $product->fresh()->current_stock);
    }

    // ── 8. Jual keping (base) eksplisit → stok -3, harga 15.000 ──────────

    public function test_jual_satuan_dasar_eksplisit(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(50);
        [$keping] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 3, 'unit_id' => $keping->id],
        ]));

        $this->assertEquals(47, (float) $product->fresh()->current_stock);

        $item = SaleItem::where('sale_id', $saleId)->first();
        $this->assertEquals('3.000', $item->quantity_base);
        $this->assertEquals('15000.00', $item->unit_price); // harga keping
        $this->assertEquals('45000.00', $item->subtotal);
    }

    // ── 9. Jual campuran dus + keping → total benar ────────────────────────

    public function test_jual_campuran_dus_dan_keping(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [$keping, $dus] = $this->keramikUnits($product);

        $saleId = $this->makeSale($kasir, $this->salePayload([
            ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
            ['product_id' => $product->id, 'quantity' => 3, 'unit_id' => $keping->id],
        ]));

        // Stok: 100 - 8 - 3 = 89
        $this->assertEquals(89, (float) $product->fresh()->current_stock);

        // Total: 2×55000 + 3×15000 = 155000
        $sale = Sale::find($saleId);
        $this->assertEquals('155000.00', $sale->total_amount);
    }

    // ── 10. amount_paid divalidasi terhadap total harga satuan benar ───────

    public function test_pembayaran_divalidasi_terhadap_total_multi_unit(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);

        // Bayar 100.000 < 110.000 (2 dus) → ditolak
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload(
                [['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id]],
                ['amount_paid' => 100000]
            ))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'kurang dari total'));

        // Stok tidak berubah
        $this->assertEquals(100, (float) $product->fresh()->current_stock);
    }

    // ── 11. Stok 6 keping, jual 2 dus (butuh 8) → 422 ─────────────────────

    public function test_stok_tidak_cukup_setelah_konversi_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(6);
        [, $dus] = $this->keramikUnits($product);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload([
                ['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id],
            ]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'tidak mencukupi'));

        $this->assertEquals(6, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
    }

    // ── 12. Unit nonaktif ditolak ─────────────────────────────────────────

    public function test_unit_nonaktif_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);
        $dus->update(['is_active' => false]);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload([
                ['product_id' => $product->id, 'quantity' => 1, 'unit_id' => $dus->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.unit_id']);
    }

    // ── 13. Unit milik produk lain ditolak (IDOR) ─────────────────────────

    public function test_unit_milik_produk_lain_ditolak(): void
    {
        $kasir = $this->kasir();
        $product1 = $this->product(100);
        $product2 = $this->product(100, ['unit' => 'sak']);
        [, $dusP1] = $this->keramikUnits($product1);
        $this->keramikUnits($product2);

        // Gunakan unit milik product1 pada item product2
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload([
                ['product_id' => $product2->id, 'quantity' => 1, 'unit_id' => $dusP1->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.unit_id']);
    }

    // ── 14. Idempotency tetap berfungsi dengan unit ───────────────────────

    public function test_idempotency_tetap_berfungsi_dengan_unit(): void
    {
        $kasir = $this->kasir();
        $product = $this->product(100);
        [, $dus] = $this->keramikUnits($product);
        $key = 'sale-ikey-'.uniqid();

        $payload = $this->salePayload(
            [['product_id' => $product->id, 'quantity' => 2, 'unit_id' => $dus->id]],
            ['idempotency_key' => $key]
        );

        $this->makeSale($kasir, $payload);
        $this->assertEquals(92, (float) $product->fresh()->current_stock);

        // Request ulang dengan key sama — tidak ada transaksi ganda
        $this->makeSale($kasir, $payload);
        $this->assertEquals(92, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 1);
    }

    // ── 15. Rollback: item kedua gagal → stok item pertama utuh ───────────

    public function test_rollback_atomik_multi_item_multi_unit(): void
    {
        $kasir = $this->kasir();
        $p1 = $this->product(100);
        $p2 = $this->product(6); // stok 6 — item kedua gagal
        [, $dusP1] = $this->keramikUnits($p1);
        [, $dusP2] = $this->keramikUnits($p2);

        // Item 1: 2 dus (8) dari 100 — OK
        // Item 2: 2 dus (8) dari 6 — GAGAL
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload([
                ['product_id' => $p1->id, 'quantity' => 2, 'unit_id' => $dusP1->id],
                ['product_id' => $p2->id, 'quantity' => 2, 'unit_id' => $dusP2->id],
            ]))
            ->assertStatus(422);

        // Tidak ada perubahan stok sama sekali
        $this->assertEquals(100, (float) $p1->fresh()->current_stock);
        $this->assertEquals(6, (float) $p2->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
