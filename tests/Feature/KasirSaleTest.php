<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kasir Sales API — 24 scenarios.
 *
 * Routes under test (admin_kasir only):
 *   POST /api/v1/kasir/sales
 *   GET  /api/v1/kasir/sales
 *   GET  /api/v1/kasir/sales/{sale}
 *   POST /api/v1/kasir/sales/{sale}/cancel
 *
 * Product search uses existing shared endpoint:
 *   GET  /api/v1/items/search  (accessible by both roles)
 */
class KasirSaleTest extends TestCase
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

    private function productWithStock(float $stock, ?float $price = 50000): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(['selling_price' => $price]);
        $p->getConnection()->table('products')->where('id', $p->id)->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    private function salePayload(int $productId, float $qty = 2, array $overrides = []): array
    {
        return array_merge([
            'items' => [['product_id' => $productId, 'quantity' => $qty]],
        ], $overrides);
    }

    // ── 1. Penjualan berhasil — stok berkurang ────────────────────────────

    public function test_penjualan_berhasil_stok_berkurang(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 75000);

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 3))
            ->assertStatus(201)
            ->assertJsonStructure(['sale' => ['id', 'sale_number', 'total_amount', 'items']]);

        // Stok berkurang 3
        $this->assertEquals(7, (float) $product->fresh()->current_stock);

        // Total = 3 × 75000
        $this->assertEquals(225000, (float) $response->json('sale.total_amount'));
    }

    // ── 2. Stock movement tercatat dengan benar ───────────────────────────

    public function test_stock_movement_tercatat_dengan_benar(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(20);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 5))
            ->assertStatus(201);

        $movement = StockMovement::first();
        $this->assertNotNull($movement);
        $this->assertSame('sale', $movement->movement_type);
        $this->assertEquals(-5, (float) $movement->quantity);
        $this->assertEquals(20, (float) $movement->stock_before);
        $this->assertEquals(15, (float) $movement->stock_after);
        $this->assertSame(Sale::class, $movement->source_type);
        $this->assertEquals($kasir->id, $movement->user_id);
    }

    // ── 3. Stok tidak mencukupi ditolak ──────────────────────────────────

    public function test_stok_tidak_mencukupi_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(3);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 10))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'tidak mencukupi'));

        // Stok tidak berubah
        $this->assertEquals(3, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 4. Rollback jika salah satu item gagal ────────────────────────────

    public function test_rollback_jika_salah_satu_item_gagal(): void
    {
        $kasir = $this->kasir();
        $p1 = $this->productWithStock(10);
        $p2 = $this->productWithStock(2); // item kedua akan gagal

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', [
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 3],
                    ['product_id' => $p2->id, 'quantity' => 5], // stok 2 < 5
                ],
            ])
            ->assertStatus(422);

        // Kedua produk tidak berubah
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(2, (float) $p2->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 5. Subtotal dan total dihitung dengan benar ───────────────────────

    public function test_subtotal_dan_total_dihitung_benar(): void
    {
        $kasir = $this->kasir();
        $p1 = $this->productWithStock(10, 50000); // 2 × 50000 = 100000
        $p2 = $this->productWithStock(10, 30000); // 3 × 30000 = 90000

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', [
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 2],
                    ['product_id' => $p2->id, 'quantity' => 3],
                ],
            ])
            ->assertStatus(201);

        $this->assertEquals(190000, (float) $response->json('sale.total_amount'));

        $saleItems = SaleItem::all();
        $this->assertCount(2, $saleItems);
    }

    // ── 6. snapshot harga tersimpan ───────────────────────────────────────

    public function test_harga_tersimpan_sebagai_snapshot_saat_penjualan(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 80000);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        // Ubah harga produk setelah penjualan
        $product->update(['selling_price' => 999999]);

        $saleItem = SaleItem::where('sale_id', $saleId)->first();
        // Harga di sale_items harus masih 80000, bukan 999999
        $this->assertEquals(80000, (float) $saleItem->unit_price);
    }

    // ── 7. Idempotency mencegah penjualan ganda ───────────────────────────

    public function test_idempotency_mencegah_penjualan_ganda(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(20);
        $key = 'ikey-sale-'.uniqid();

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 5, ['idempotency_key' => $key]))
            ->assertStatus(201);

        $this->assertEquals(15, (float) $product->fresh()->current_stock);

        // Request ulang dengan key yang sama
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 5, ['idempotency_key' => $key]))
            ->assertStatus(201);

        // Stok tidak berubah lagi — penjualan ganda dicegah
        $this->assertEquals(15, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    // ── 8. admin_gudang tidak bisa akses endpoint kasir ──────────────────

    public function test_admin_gudang_tidak_bisa_akses_endpoint_kasir(): void
    {
        $gudang = $this->gudang();
        $product = $this->productWithStock(10);

        $this->actingAs($gudang, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->assertStatus(403);

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/kasir/sales')
            ->assertStatus(403);
    }

    // ── 9. Tanpa autentikasi ditolak ──────────────────────────────────────

    public function test_tanpa_autentikasi_ditolak(): void
    {
        $this->postJson('/api/v1/kasir/sales', [])->assertStatus(401);
        $this->getJson('/api/v1/kasir/sales')->assertStatus(401);
    }

    // ── 10. Riwayat penjualan kasir ───────────────────────────────────────

    public function test_riwayat_penjualan_kasir(): void
    {
        $kasir = $this->kasir();
        $kasir2 = $this->kasir();
        $product = $this->productWithStock(50);

        // Kasir 1 buat 2 penjualan
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1));
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1));
        // Kasir 2 buat 1 penjualan
        $this->actingAs($kasir2, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1));

        // Kasir 1 hanya melihat miliknya
        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/kasir/sales')
            ->assertOk();

        $this->assertSame(2, $response->json('meta.total'));
    }

    // ── 11. Detail penjualan ──────────────────────────────────────────────

    public function test_detail_penjualan_dapat_dilihat(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 60000);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2))
            ->json('sale.id');

        $this->actingAs($kasir, 'sanctum')
            ->getJson("/api/v1/kasir/sales/{$saleId}")
            ->assertOk()
            ->assertJsonPath('sale.id', $saleId)
            ->assertJsonStructure(['sale' => ['items']]);
    }

    // ── 12. Kasir tidak bisa lihat penjualan kasir lain ──────────────────

    public function test_kasir_tidak_bisa_lihat_penjualan_kasir_lain(): void
    {
        $kasir1 = $this->kasir();
        $kasir2 = $this->kasir();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir1, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        $this->actingAs($kasir2, 'sanctum')
            ->getJson("/api/v1/kasir/sales/{$saleId}")
            ->assertStatus(403);
    }

    // ── 13. Barang nonaktif ditolak ───────────────────────────────────────

    public function test_barang_nonaktif_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000);
        $product->update(['is_active' => false]);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id']);
    }

    // ── 14. Pencarian produk oleh kasir ───────────────────────────────────

    public function test_kasir_dapat_mencari_produk(): void
    {
        $kasir = $this->kasir();
        $cat = Category::factory()->create();
        Product::factory()->forCategory($cat)->create(['name' => 'Semen Merah']);
        Product::factory()->forCategory($cat)->create(['name' => 'Besi Hollow']);

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/items/search?q=Semen')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame('Semen Merah', $response->json('data.0.name'));
    }

    // ── 15. Kasir hanya melihat produk aktif ─────────────────────────────

    public function test_kasir_hanya_melihat_produk_aktif(): void
    {
        $kasir = $this->kasir();
        $cat = Category::factory()->create();
        Product::factory()->forCategory($cat)->count(3)->create();
        Product::factory()->forCategory($cat)->inactive()->count(2)->create();

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/items')
            ->assertOk();

        $this->assertSame(3, $response->json('meta.total'));
    }

    // ── 16. Kuantitas nol ditolak ─────────────────────────────────────────

    public function test_kuantitas_nol_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 0))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);
    }

    // ── 17. amount_paid dan change_amount tersimpan dengan benar ─────────

    public function test_amount_paid_dan_change_amount_tersimpan(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000);

        // total = 2 × 50000 = 100000, bayar 150000 → kembalian 50000
        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2, [
                'amount_paid' => 150000,
            ]))
            ->assertStatus(201);

        $this->assertEquals(100000, (float) $response->json('sale.total_amount'));
        $this->assertEquals(150000, (float) $response->json('sale.amount_paid'));
        $this->assertEquals(50000, (float) $response->json('sale.change_amount'));
    }

    // ── 18. Penjualan tanpa amount_paid tetap berhasil ────────────────────

    public function test_penjualan_tanpa_amount_paid_berhasil(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000);

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->assertStatus(201);

        $this->assertNull($response->json('sale.amount_paid'));
        $this->assertNull($response->json('sale.change_amount'));
    }

    // ── 19. Pembatalan penjualan memulihkan stok ──────────────────────────

    public function test_pembatalan_penjualan_memulihkan_stok(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 4))
            ->json('sale.id');

        $this->assertEquals(6, (float) $product->fresh()->current_stock);

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk()
            ->assertJsonPath('sale.is_cancelled', true)
            ->assertJsonStructure(['message', 'sale' => ['cancelled_at', 'is_cancelled']]);

        // Stok kembali ke 10
        $this->assertEquals(10, (float) $product->fresh()->current_stock);
    }

    // ── 20. Pembatalan membuat sale_void StockMovement ────────────────────

    public function test_pembatalan_membuat_sale_void_movement(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 3))
            ->json('sale.id');

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();

        $voidMovement = StockMovement::where('movement_type', 'sale_void')->first();
        $this->assertNotNull($voidMovement);
        $this->assertEquals(3, (float) $voidMovement->quantity);    // positive — restock
        $this->assertEquals(7, (float) $voidMovement->stock_before); // after sale
        $this->assertEquals(10, (float) $voidMovement->stock_after); // restored
        $this->assertEquals($kasir->id, $voidMovement->user_id);
        $this->assertSame(Sale::class, $voidMovement->source_type);
        $this->assertEquals($saleId, $voidMovement->source_id);
    }

    // ── 21. Penjualan yang sudah dibatalkan tidak bisa dibatalkan lagi ────

    public function test_penjualan_sudah_dibatalkan_tidak_bisa_dibatalkan_lagi(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2))
            ->json('sale.id');

        // Batalkan pertama kali
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();

        // Coba batalkan lagi
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'sudah dibatalkan'));

        // Stok hanya dipulihkan sekali — masih 10
        $this->assertEquals(10, (float) $product->fresh()->current_stock);
    }

    // ── 22. Kasir tidak bisa batalkan penjualan milik kasir lain ─────────

    public function test_kasir_tidak_bisa_batalkan_penjualan_kasir_lain(): void
    {
        $kasir1 = $this->kasir();
        $kasir2 = $this->kasir();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir1, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2))
            ->json('sale.id');

        $this->actingAs($kasir2, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertStatus(403);

        // Stok tidak berubah
        $this->assertEquals(8, (float) $product->fresh()->current_stock);
    }

    // ── 23. admin_gudang tidak bisa mengakses cancel endpoint kasir ───────

    public function test_admin_gudang_tidak_bisa_batalkan_via_kasir_route(): void
    {
        $kasir = $this->kasir();
        $gudang = $this->gudang();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2))
            ->json('sale.id');

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertStatus(403);
    }

    // ── 24. Response cancel memuat cancelled_by ───────────────────────────

    public function test_response_cancel_memuat_cancelled_by(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $saleId = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$saleId}/cancel")
            ->assertOk();

        $this->assertNotNull($response->json('sale.cancelled_at'));
        $this->assertTrue($response->json('sale.is_cancelled'));
        $this->assertEquals($kasir->id, $response->json('sale.cancelled_by.id'));
        $this->assertEquals($kasir->name, $response->json('sale.cancelled_by.name'));
    }

    // ── 25. Pembayaran kurang dari total ditolak ──────────────────────────

    public function test_pembayaran_kurang_dari_total_ditolak(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000); // total = 2 × 50000 = 100000

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2, [
                'amount_paid' => 90000, // kurang 10000
            ]))
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'kurang dari total'));

        // Tidak ada perubahan stok
        $this->assertEquals(10, (float) $product->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 26. Pembayaran tepat sama dengan total diterima ───────────────────

    public function test_pembayaran_tepat_sama_dengan_total_diterima(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000); // total = 1 × 50000 = 50000

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1, [
                'amount_paid' => 50000,
            ]))
            ->assertStatus(201);

        $this->assertEquals(50000, (float) $response->json('sale.amount_paid'));
        $this->assertEquals(0.0, (float) $response->json('sale.change_amount'));
    }

    // ── 27. Pembayaran lebih dari total diterima, kembalian positif ───────

    public function test_pembayaran_lebih_dari_total_kembalian_positif(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 50000); // total = 2 × 50000 = 100000

        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 2, [
                'amount_paid' => 200000,
            ]))
            ->assertStatus(201);

        $this->assertEquals(200000, (float) $response->json('sale.amount_paid'));
        $this->assertEquals(100000, (float) $response->json('sale.change_amount'));
    }

    // ── 28. Stok tidak berubah saat pembayaran ditolak ────────────────────

    public function test_stok_tidak_berubah_saat_pembayaran_ditolak(): void
    {
        $kasir = $this->kasir();
        $p1 = $this->productWithStock(10, 50000);
        $p2 = $this->productWithStock(10, 30000);

        // total = 2×50000 + 1×30000 = 130000, bayar 100000 — kurang
        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', [
                'amount_paid' => 100000,
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 2],
                    ['product_id' => $p2->id, 'quantity' => 1],
                ],
            ])
            ->assertStatus(422);

        // Tidak ada perubahan stok sama sekali
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(10, (float) $p2->fresh()->current_stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 29. Filter is_cancelled=true hanya menampilkan yang dibatalkan ────

    public function test_filter_is_cancelled_true(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $sale1Id = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1)); // aktif

        // Batalkan sale pertama
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$sale1Id}/cancel");

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/kasir/sales?is_cancelled=1')
            ->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertTrue($response->json('data.0.is_cancelled'));
    }

    // ── 30. Filter is_cancelled=false hanya menampilkan yang aktif ────────

    public function test_filter_is_cancelled_false(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $sale1Id = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1)); // aktif

        // Batalkan sale pertama
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$sale1Id}/cancel");

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/kasir/sales?is_cancelled=0')
            ->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertFalse($response->json('data.0.is_cancelled'));
    }

    // ── 31. Tanpa filter is_cancelled menampilkan semua ───────────────────

    public function test_tanpa_filter_is_cancelled_tampilkan_semua(): void
    {
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $sale1Id = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1))
            ->json('sale.id');

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', $this->salePayload($product->id, 1));

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$sale1Id}/cancel");

        $response = $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/kasir/sales')
            ->assertOk();

        $this->assertSame(2, $response->json('meta.total'));
    }
}
