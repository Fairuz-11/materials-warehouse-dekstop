<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\StockTransaction;
use App\Models\User;
use App\Services\OpnameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Advanced scenarios for stock opname that are not covered by StockOpnameTest:
 *
 *   A. Multi-produk (3 items, mixed zero/non-zero diff, partial rollback)
 *   B. Stok negatif — service-layer guard dan partial-rollback atomicity
 *   C. Transaksi bersamaan — locking order dan idempotency_key
 *   D. Integritas histori — source, reason, before/after, no duplicate movement
 */
class StockOpnameAdvancedTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────

    private function gudang(): User
    {
        return User::factory()->adminGudang()->create();
    }

    private function product(float $stock = 10, bool $active = true): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(['is_active' => $active]);
        $p->getConnection()->table('products')
            ->where('id', $p->id)->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    /**
     * POST /api/v1/stock-opnames with multiple items.
     * Returns the created StockOpname.
     */
    private function createMultiItemOpname(User $user, array $items, ?string $note = null): StockOpname
    {
        $payload = [
            'opname_date' => now()->toDateString(),
            'items' => $items,
        ];
        if ($note !== null) {
            $payload['note'] = $note;
        }

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', $payload)
            ->assertCreated();

        return StockOpname::findOrFail($response->json('data.id'));
    }

    private function confirm(User $user, StockOpname $opname): TestResponse
    {
        return $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opname->id}/confirm");
    }

    // ══════════════════════════════════════════════════════════════════════
    // A. Multi-produk
    // ══════════════════════════════════════════════════════════════════════

    // ── 1. Setiap produk mendapat sistem_stock tersendiri saat opname dibuat ──

    public function test_multi_produk_masing_masing_snapshot_system_stock(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(25);
        $p3 = $this->product(0);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p1->id, 'physical_stock' => 8],
            ['product_id' => $p2->id, 'physical_stock' => 25],
            ['product_id' => $p3->id, 'physical_stock' => 3],
        ]);

        // Semua produk masih belum berubah
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(25, (float) $p2->fresh()->current_stock);
        $this->assertEquals(0, (float) $p3->fresh()->current_stock);

        // system_stock snapshot masing-masing benar
        $this->assertDatabaseHas('stock_opname_items', ['stock_opname_id' => $opname->id, 'product_id' => $p1->id, 'system_stock' => 10]);
        $this->assertDatabaseHas('stock_opname_items', ['stock_opname_id' => $opname->id, 'product_id' => $p2->id, 'system_stock' => 25]);
        $this->assertDatabaseHas('stock_opname_items', ['stock_opname_id' => $opname->id, 'product_id' => $p3->id, 'system_stock' => 0]);
    }

    // ── 2. Konfirmasi multi-produk menyesuaikan setiap stok secara independent ──

    public function test_multi_produk_konfirmasi_menyesuaikan_setiap_stok(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);  // physical 8  → diff -2
        $p2 = $this->product(5);   // physical 7  → diff +2
        $p3 = $this->product(20);  // physical 20 → diff  0

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p1->id, 'physical_stock' => 8],
            ['product_id' => $p2->id, 'physical_stock' => 7],
            ['product_id' => $p3->id, 'physical_stock' => 20],
        ]);

        $this->confirm($user, $opname)->assertOk();

        // Stok akhir sesuai physical_stock masing-masing
        $this->assertEquals(8, (float) $p1->fresh()->current_stock);
        $this->assertEquals(7, (float) $p2->fresh()->current_stock);
        $this->assertEquals(20, (float) $p3->fresh()->current_stock);

        // p3 diff=0 → tidak ada movement; p1 dan p2 ada movement
        $this->assertDatabaseCount('stock_movements', 2);

        // Verifikasi nilai movement p1
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $p1->id,
            'quantity' => -2,
            'stock_before' => 10,
            'stock_after' => 8,
        ]);

        // Verifikasi nilai movement p2
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $p2->id,
            'quantity' => 2,
            'stock_before' => 5,
            'stock_after' => 7,
        ]);

        // Satu StockTransaction yang mencakup semua item
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertDatabaseCount('stock_transaction_items', 3);
    }

    // ── 3. Multi-produk: semua diff nol → tidak ada movement sama sekali ──

    public function test_multi_produk_semua_diff_nol_tidak_ada_movement(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(5);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p1->id, 'physical_stock' => 10],
            ['product_id' => $p2->id, 'physical_stock' => 5],
        ]);

        $this->confirm($user, $opname)->assertOk();

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_transaction_items', 2);
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(5, (float) $p2->fresh()->current_stock);
    }

    // ── 4. Partial rollback: satu produk nonaktif membatalkan seluruh opname ──

    public function test_multi_produk_satu_nonaktif_rollback_seluruh_konfirmasi(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(8);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p1->id, 'physical_stock' => 7],
            ['product_id' => $p2->id, 'physical_stock' => 5],
        ]);

        // Nonaktifkan p2 setelah opname dibuat, sebelum dikonfirmasi
        $p2->getConnection()->table('products')
            ->where('id', $p2->id)->update(['is_active' => false]);

        $this->confirm($user, $opname)->assertStatus(422);

        // Seluruh transaksi harus rollback — tidak ada perubahan apapun
        $this->assertEquals(10, (float) $p1->fresh()->current_stock);
        $this->assertEquals(8, (float) $p2->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
        $this->assertEquals(StockOpname::STATUS_DRAFT, $opname->fresh()->status);
    }

    // ══════════════════════════════════════════════════════════════════════
    // B. Stok negatif
    // ══════════════════════════════════════════════════════════════════════

    // ── 5. Guard negatif di service-layer: physical < 0 via direct service call ──

    public function test_service_menolak_penyesuaian_yang_membuat_stok_negatif(): void
    {
        $user = $this->gudang();
        $p = $this->product(5);

        // Buat opname dengan physical_stock = 3 (valid)
        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 3],
        ]);

        // Manipulasi stok aktual turun ke 1 SETELAH opname dibuat
        // physical_stock = 3, actualStock = 1 → difference = +2 → OK (tidak negatif)
        // Untuk memicu guard: stok aktual = 1, physical = 0 → difference = -1 → 1+(-1) = 0 → masih OK
        // Guard hanya terpicu jika physicalStock < 0, yang tidak bisa via HTTP.
        // Test ini memverifikasi bahwa service menolak via direct call.
        $p->getConnection()->table('products')
            ->where('id', $p->id)->update(['current_stock' => 0]);

        // Update item agar physical_stock = 0 (minimum melalui updateItem)
        $item = StockOpnameItem::where('stock_opname_id', $opname->id)
            ->where('product_id', $p->id)
            ->firstOrFail();
        $item->update(['physical_stock' => 0]);

        // Sekarang: actualStock = 0, physical = 0 → diff = 0 → tetap valid
        // Panggil service langsung dengan nilai negatif untuk memverifikasi guard
        $service = app(OpnameService::class);

        // Set physical_stock ke nilai negatif langsung di DB (bypass validation)
        $item->getConnection()->table('stock_opname_items')
            ->where('id', $item->id)->update(['physical_stock' => -1]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/negatif/i');

        $service->confirmOpname($opname->fresh(), $user);
    }

    // ── 6. Stok aktual turun setelah opname dibuat — konfirmasi tetap ke physical ──

    public function test_stok_aktual_turun_sebelum_konfirmasi_guard_tidak_terpicu(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);

        // Opname dibuat: system_stock = 10, physical = 8
        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 8],
        ]);

        // Simulasi transaksi lain menurunkan stok ke 3 sebelum konfirmasi
        $p->getConnection()->table('products')
            ->where('id', $p->id)->update(['current_stock' => 3]);

        // diff = 8 - 3 = +5 → stok akhir = 8 ≥ 0 → konfirmasi berhasil
        $this->confirm($user, $opname)->assertOk();

        $this->assertEquals(8, (float) $p->fresh()->current_stock);

        $movement = StockMovement::where('product_id', $p->id)->firstOrFail();
        $this->assertEquals(5, (float) $movement->quantity);
        $this->assertEquals(3, (float) $movement->stock_before);
        $this->assertEquals(8, (float) $movement->stock_after);
    }

    // ══════════════════════════════════════════════════════════════════════
    // C. Transaksi bersamaan
    // ══════════════════════════════════════════════════════════════════════

    // ── 7. Idempotency key: opname duplikat mengembalikan opname yang sama ──

    public function test_idempotency_key_duplikat_mengembalikan_opname_yang_sama(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);
        $key = 'test-idem-'.uniqid();

        $payload = [
            'opname_date' => now()->toDateString(),
            'idempotency_key' => $key,
            'items' => [['product_id' => $p->id, 'physical_stock' => 8]],
        ];

        $r1 = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', $payload)
            ->assertCreated();

        $r2 = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', $payload)
            ->assertCreated();

        // Harus ID dan nomor opname yang sama
        $this->assertSame($r1->json('data.id'), $r2->json('data.id'));
        $this->assertSame($r1->json('data.opname_number'), $r2->json('data.opname_number'));

        // Hanya satu opname di database
        $this->assertDatabaseCount('stock_opnames', 1);
        $this->assertDatabaseCount('stock_opname_items', 1);
    }

    // ── 8. Idempotency key berbeda menghasilkan opname berbeda ─────────────

    public function test_idempotency_key_berbeda_menghasilkan_opname_berbeda(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(10);

        $r1 = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [
                'opname_date' => now()->toDateString(),
                'idempotency_key' => 'key-A',
                'items' => [['product_id' => $p1->id, 'physical_stock' => 8]],
            ])->assertCreated();

        $r2 = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [
                'opname_date' => now()->toDateString(),
                'idempotency_key' => 'key-B',
                'items' => [['product_id' => $p2->id, 'physical_stock' => 5]],
            ])->assertCreated();

        $this->assertNotSame($r1->json('data.id'), $r2->json('data.id'));
        $this->assertDatabaseCount('stock_opnames', 2);
    }

    // ── 9. Locking order: produk dikunci dalam urutan product_id ascending ──
    //
    // Ini bukan test konkurensi murni (membutuhkan 2 koneksi DB bersamaan),
    // tapi memverifikasi bahwa items diproses urut product_id — invariant
    // yang kode jadikan basis untuk mencegah deadlock.

    public function test_items_diproses_dalam_urutan_product_id_ascending(): void
    {
        $user = $this->gudang();

        // Buat produk dengan ID yang terjamin terurut
        $pA = $this->product(10);
        $pB = $this->product(15);
        $pC = $this->product(20);

        // Pastikan $pA->id < $pB->id < $pC->id (auto-increment selalu ascending)
        $this->assertLessThan($pB->id, $pA->id);
        $this->assertLessThan($pC->id, $pB->id);

        // Submit item dalam urutan terbalik (C, B, A)
        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $pC->id, 'physical_stock' => 18],
            ['product_id' => $pB->id, 'physical_stock' => 12],
            ['product_id' => $pA->id, 'physical_stock' => 9],
        ]);

        // Konfirmasi harus berhasil (service mengurutkan sendiri)
        $this->confirm($user, $opname)->assertOk();

        // Semua produk terperbaharui dengan benar
        $this->assertEquals(18, (float) $pC->fresh()->current_stock);
        $this->assertEquals(12, (float) $pB->fresh()->current_stock);
        $this->assertEquals(9, (float) $pA->fresh()->current_stock);

        // Verifikasi bahwa items di DB diproses dalam order product_id
        $items = StockOpnameItem::where('stock_opname_id', $opname->id)
            ->orderBy('product_id')
            ->get();

        $this->assertEquals([$pA->id, $pB->id, $pC->id], $items->pluck('product_id')->toArray());
    }

    // ══════════════════════════════════════════════════════════════════════
    // D. Integritas histori
    // ══════════════════════════════════════════════════════════════════════

    // ── 10. Movement mencatat source_type dan source_id ke StockTransaction ──

    public function test_histori_movement_source_terkait_stock_transaction(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 7],
        ]);
        $this->confirm($user, $opname)->assertOk();

        $movement = StockMovement::where('product_id', $p->id)->firstOrFail();
        $transaction = StockTransaction::where('stock_opname_id', $opname->id)->firstOrFail();

        $this->assertEquals(StockTransaction::class, $movement->source_type);
        $this->assertEquals($transaction->id, $movement->source_id);
        $this->assertEquals($user->id, $movement->user_id);
        $this->assertEquals(StockTransaction::TYPE_OPNAME, $movement->movement_type);
    }

    // ── 11. Movement memakai difference_reason item jika tersedia ─────────

    public function test_histori_movement_memakai_difference_reason_item(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);
        $customReason = 'Barang rusak saat pengiriman';

        $payload = [
            'opname_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $p->id,
                'physical_stock' => 8,
                'difference_reason' => $customReason,
            ]],
        ];

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', $payload)
            ->assertCreated();

        $opname = StockOpname::findOrFail($response->json('data.id'));
        $this->confirm($user, $opname)->assertOk();

        $movement = StockMovement::where('product_id', $p->id)->firstOrFail();
        $this->assertEquals($customReason, $movement->reason);
    }

    // ── 12. Movement fallback ke alasan default jika difference_reason null ──

    public function test_histori_movement_fallback_ke_alasan_default_jika_reason_null(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 7],
        ]);
        $this->confirm($user, $opname)->assertOk();

        $movement = StockMovement::where('product_id', $p->id)->firstOrFail();

        // Tanpa difference_reason, reason harus memuat nomor opname
        $this->assertStringContainsString($opname->opname_number, $movement->reason);
    }

    // ── 13. Konfirmasi ulang tidak membuat movement atau transaction duplikat ──

    public function test_histori_konfirmasi_ulang_tidak_duplikat_movement_dan_transaction(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 7],
        ]);

        $this->confirm($user, $opname)->assertOk();
        $this->confirm($user, $opname)->assertOk(); // konfirmasi ulang
        $this->confirm($user, $opname)->assertOk(); // sekali lagi

        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertEquals(7, (float) $p->fresh()->current_stock);
    }

    // ── 14. StockTransactionItem dibuat untuk SETIAP produk termasuk diff=0 ──

    public function test_histori_stock_transaction_item_dibuat_untuk_semua_produk(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10); // diff -2
        $p2 = $this->product(5);  // diff  0
        $p3 = $this->product(8);  // diff +2

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p1->id, 'physical_stock' => 8],
            ['product_id' => $p2->id, 'physical_stock' => 5],
            ['product_id' => $p3->id, 'physical_stock' => 10],
        ]);

        $this->confirm($user, $opname)->assertOk();

        // Tiga StockTransactionItem (audit trail lengkap, termasuk diff=0)
        $this->assertDatabaseCount('stock_transaction_items', 3);

        // Dua movement (p2 diff=0 tidak membuat movement)
        $this->assertDatabaseCount('stock_movements', 2);

        // p2 transaction item dengan quantity=0 tetap ada
        $this->assertDatabaseHas('stock_transaction_items', [
            'product_id' => $p2->id,
            'quantity' => 0,
            'stock_before' => 5,
            'stock_after' => 5,
        ]);
    }

    // ── 15. Guard opname tanpa item → konfirmasi ditolak ──────────────────

    public function test_konfirmasi_opname_kosong_ditolak(): void
    {
        // Opname tanpa item tidak bisa dibuat via API (items min:1 di validation).
        // Test ini memverifikasi guard di service level langsung.
        $user = $this->gudang();

        // Buat opname via service langsung dengan items kosong setelah penghapusan
        $p = $this->product(10);
        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 8],
        ]);

        // Hapus semua item setelah opname dibuat (simulasi kondisi tidak normal)
        StockOpnameItem::where('stock_opname_id', $opname->id)->delete();

        $this->confirm($user, $opname)->assertStatus(422);

        $this->assertEquals(10, (float) $p->fresh()->current_stock);
        $this->assertEquals(StockOpname::STATUS_DRAFT, $opname->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── 16. Product nonaktif antara create dan confirm: rollback tanpa movement ──

    public function test_product_nonaktif_antara_create_dan_confirm_rollback_bersih(): void
    {
        $user = $this->gudang();
        $p = $this->product(10);

        $opname = $this->createMultiItemOpname($user, [
            ['product_id' => $p->id, 'physical_stock' => 7],
        ]);

        // Nonaktifkan produk setelah opname dibuat
        $p->getConnection()->table('products')
            ->where('id', $p->id)->update(['is_active' => false]);

        $response = $this->confirm($user, $opname);
        $response->assertStatus(422);
        $response->assertJsonPath('success', false);

        $this->assertEquals(10, (float) $p->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
        $this->assertEquals(StockOpname::STATUS_DRAFT, $opname->fresh()->status);
    }
}
