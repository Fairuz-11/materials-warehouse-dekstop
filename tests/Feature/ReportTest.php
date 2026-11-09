<?php

namespace Tests\Feature;

use App\Exports\StockReportExport;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reports API — tests for 5 report endpoints + export endpoints.
 *
 * Routes under test:
 *   GET /api/v1/reports/stock
 *   GET /api/v1/reports/stock-movements
 *   GET /api/v1/reports/stock-in
 *   GET /api/v1/reports/stock-out
 *   GET /api/v1/reports/stock-opnames
 *   GET /api/v1/exports/{report}/excel
 *   GET /api/v1/exports/{report}/pdf
 */
class ReportTest extends TestCase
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

    private function productWithStock(float $stock = 0, float $minStock = 0): Product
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

    private function createOpname(User $user, Product $product, float $physicalStock): StockOpname
    {
        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [
                'opname_date' => now()->toDateString(),
                'items' => [['product_id' => $product->id, 'physical_stock' => $physicalStock]],
            ]);

        $response->assertCreated();

        return StockOpname::findOrFail($response->json('data.id'));
    }

    // ── 1. Laporan stok: filter kategori bekerja ───────────────────────────

    public function test_laporan_stok_filter_kategori_bekerja(): void
    {
        $user = $this->gudang();
        $cat1 = Category::factory()->create();
        $cat2 = Category::factory()->create();
        Product::factory()->forCategory($cat1)->count(3)->create();
        Product::factory()->forCategory($cat2)->count(2)->create();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/reports/stock?category_id={$cat1->id}")
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    // ── 2. Laporan stok: search nama/kode bekerja ──────────────────────────

    public function test_laporan_stok_search_bekerja(): void
    {
        $user = $this->gudang();
        Product::factory()->create(['name' => 'Semen Tiga Roda']);
        Product::factory()->create(['name' => 'Cat Tembok']);
        Product::factory()->create(['name' => 'Semen Gresik']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock?search=Semen')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    // ── 3. Laporan stok: filter kondisi stok bekerja ───────────────────────

    public function test_laporan_stok_filter_kondisi_bekerja(): void
    {
        $user = $this->gudang();
        $this->productWithStock(0, 5);   // out_of_stock
        $this->productWithStock(3, 5);   // low_stock
        $this->productWithStock(10, 5);  // normal

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock?stock_condition=out_of_stock')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock?stock_condition=low_stock')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock?stock_condition=normal')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ── 4. Laporan pergerakan stok: filter movement_type ──────────────────

    public function test_laporan_pergerakan_filter_jenis_bekerja(): void
    {
        $user = $this->gudang();
        $p1 = $this->productWithStock(0);
        $p2 = $this->productWithStock(20);

        $this->confirmStockIn($user, $p1, 10);
        $this->confirmStockOut($user, $p2, 5);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-movements?movement_type=stock_in')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.movement_type', 'stock_in');
    }

    // ── 5. Laporan pergerakan stok: filter tanggal ───────────────────────

    public function test_laporan_pergerakan_filter_tanggal_bekerja(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 10);

        $today = now()->toDateString();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/reports/stock-movements?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $future = now()->addDays(10)->toDateString();
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/reports/stock-movements?date_from={$future}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ── 6. Laporan stok masuk: menampilkan data confirmed ────────────────

    public function test_laporan_stok_masuk_menampilkan_data_confirmed(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 15);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-in')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.quantity', '15.000')
            ->assertJsonPath('data.0.product.code', $p->code);
    }

    // ── 7. Laporan stok masuk: draft tidak muncul ─────────────────────────

    public function test_laporan_stok_masuk_tidak_menampilkan_draft(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);

        // Buat draft saja, tidak confirm
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-in', [
                'transaction_date' => now()->toDateString(),
                'items' => [['product_id' => $p->id, 'quantity' => 50]],
            ])->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-in')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ── 8. Laporan stok keluar: menampilkan data confirmed ────────────────

    public function test_laporan_stok_keluar_menampilkan_data_confirmed(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(20);
        $this->confirmStockOut($user, $p, 8);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-out')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.code', $p->code);
    }

    // ── 9. Laporan stock opname: menampilkan selisih dengan benar ─────────

    public function test_laporan_opname_menampilkan_selisih_dengan_benar(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(10);
        $opname = $this->createOpname($user, $p, 7); // diff = -3

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opname->id}/confirm")
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-opnames')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.opname_number', $opname->opname_number)
            ->assertJsonPath('data.0.items.0.system_stock', '10.000')
            ->assertJsonPath('data.0.items.0.physical_stock', '7.000')
            ->assertJsonPath('data.0.items.0.difference', '-3.000');
    }

    // ── 10. Pagination bekerja untuk semua laporan ────────────────────────

    public function test_pagination_bekerja_untuk_laporan_stok(): void
    {
        $user = $this->gudang();
        Product::factory()->count(20)->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock?per_page=5')
            ->assertOk();

        $this->assertCount(5, $response->json('data'));
        $this->assertSame(20, $response->json('meta.total'));
    }

    // ── 11. Filter user bekerja untuk laporan pergerakan ──────────────────

    public function test_filter_user_bekerja_untuk_laporan_pergerakan(): void
    {
        $user1 = $this->gudang();
        $user2 = $this->gudang();
        $p1 = $this->productWithStock(0);
        $p2 = $this->productWithStock(0);

        $this->confirmStockIn($user1, $p1, 5);
        $this->confirmStockIn($user2, $p2, 8);

        $this->actingAs($user1, 'sanctum')
            ->getJson("/api/v1/reports/stock-movements?user_id={$user1->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ── 12. User tanpa autentikasi ditolak ─────────────────────────────────

    public function test_tanpa_autentikasi_ditolak_semua_laporan(): void
    {
        $this->getJson('/api/v1/reports/stock')->assertStatus(401);
        $this->getJson('/api/v1/reports/stock-movements')->assertStatus(401);
        $this->getJson('/api/v1/reports/stock-in')->assertStatus(401);
        $this->getJson('/api/v1/reports/stock-out')->assertStatus(401);
        $this->getJson('/api/v1/reports/stock-opnames')->assertStatus(401);
    }

    // ── 13. admin_kasir ditolak ───────────────────────────────────────────

    public function test_admin_kasir_ditolak_semua_laporan(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/reports/stock')->assertStatus(403);
        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/reports/stock-movements')->assertStatus(403);
        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/reports/stock-in')->assertStatus(403);
        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/reports/stock-out')->assertStatus(403);
        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/reports/stock-opnames')->assertStatus(403);
    }

    // ── 14. Export Excel menghasilkan file .xlsx ──────────────────────────

    public function test_export_excel_stok_menghasilkan_file_xlsx(): void
    {
        $user = $this->gudang();
        Product::factory()->count(3)->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock/excel');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    public function test_export_excel_pergerakan_menghasilkan_file_xlsx(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-movements/excel');

        $response->assertStatus(200);
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    public function test_export_excel_stok_masuk_menghasilkan_file_xlsx(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-in/excel');

        $response->assertStatus(200);
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    public function test_export_excel_stok_keluar_menghasilkan_file_xlsx(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(20);
        $this->confirmStockOut($user, $p, 5);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-out/excel');

        $response->assertStatus(200);
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    public function test_export_excel_opname_menghasilkan_file_xlsx(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(10);
        $opname = $this->createOpname($user, $p, 7);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opname->id}/confirm");

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/excel');

        $response->assertStatus(200);
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    // ── 15. Export PDF menghasilkan file .pdf ──────────────────────────────

    public function test_export_pdf_stok_menghasilkan_file_pdf(): void
    {
        $user = $this->gudang();
        Product::factory()->count(3)->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock/pdf');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_pdf_pergerakan_menghasilkan_file_pdf(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-movements/pdf');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_pdf_stok_masuk_menghasilkan_file_pdf(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(0);
        $this->confirmStockIn($user, $p, 10);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-in/pdf');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_pdf_stok_keluar_menghasilkan_file_pdf(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(20);
        $this->confirmStockOut($user, $p, 5);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-out/pdf');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_pdf_opname_menghasilkan_file_pdf(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(10);
        $opname = $this->createOpname($user, $p, 7);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opname->id}/confirm");

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/pdf');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_export_pdf_menghormati_filter_kategori(): void
    {
        $user = $this->gudang();
        $cat1 = Category::factory()->create();
        $cat2 = Category::factory()->create();

        $p1 = Product::factory()->forCategory($cat1)->create(['name' => 'Produk-Alpha-CAT1']);
        $p2 = Product::factory()->forCategory($cat1)->create(['name' => 'Produk-Beta-CAT1']);
        Product::factory()->forCategory($cat2)->create(['name' => 'Produk-Gamma-CAT2']);

        // ── Verify via Export class data (no PDF parser needed) ───────────────
        // StockReportExport::view() returns a Blade View with $products collection.
        // We call it directly to verify the filter is applied to the data layer
        // without relying on file-size heuristics or a PDF parser.
        $exportAll = new StockReportExport;
        $productsAll = $exportAll->view()->getData()['products'];
        $this->assertCount(3, $productsAll, 'Without filter: all 3 active products');

        $exportFiltered = new StockReportExport(categoryId: $cat1->id);
        $productsFiltered = $exportFiltered->view()->getData()['products'];
        $this->assertCount(2, $productsFiltered, 'With filter: only cat1 products');
        $this->assertTrue($productsFiltered->every(fn ($p) => $p->category_id === $cat1->id));
        $this->assertFalse(
            $productsFiltered->contains('category_id', $cat2->id),
            'cat2 products must not appear in filtered export'
        );

        // ── Also verify the HTTP endpoint produces a valid PDF with the filter ─
        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/exports/stock/pdf?category_id={$cat1->id}");

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    // ── 16. Export menghormati filter ──────────────────────────────────────

    public function test_export_menghormati_filter_kategori(): void
    {
        $user = $this->gudang();
        $cat1 = Category::factory()->create();
        $cat2 = Category::factory()->create();
        Product::factory()->forCategory($cat1)->count(3)->create();
        Product::factory()->forCategory($cat2)->count(2)->create();

        // ── Verify via Export class data (authoritative proof) ────────────────
        $exportAll = new StockReportExport;
        $this->assertCount(5, $exportAll->view()->getData()['products']);

        $exportFiltered = new StockReportExport(categoryId: $cat1->id);
        $filteredProducts = $exportFiltered->view()->getData()['products'];
        $this->assertCount(3, $filteredProducts);
        $this->assertTrue($filteredProducts->every(fn ($p) => $p->category_id === $cat1->id));

        // ── Also verify the HTTP endpoint returns a valid XLSX ────────────────
        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/exports/stock/excel?category_id={$cat1->id}");

        $response->assertStatus(200);
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    // ── 17. Export tidak mengubah stok maupun data transaksi ───────────────

    public function test_export_tidak_mengubah_stok_atau_data(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(15);
        $this->confirmStockIn($user, $p, 10);

        $stockBefore = (float) $p->fresh()->current_stock;
        $movementCount = StockMovement::count();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock/excel')
            ->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock/pdf')
            ->assertStatus(200);

        $this->assertEquals($stockBefore, (float) $p->fresh()->current_stock);
        $this->assertEquals($movementCount, StockMovement::count());
    }

    // ── 18. Export tanpa autentikasi ditolak ───────────────────────────────

    public function test_export_tanpa_autentikasi_ditolak(): void
    {
        $this->getJson('/api/v1/exports/stock/excel')->assertStatus(401);
        $this->getJson('/api/v1/exports/stock/pdf')->assertStatus(401);
    }

    // ── 19. Export admin_kasir ditolak ────────────────────────────────────

    public function test_export_admin_kasir_ditolak(): void
    {
        $this->actingAs($this->kasir(), 'sanctum')
            ->getJson('/api/v1/exports/stock/excel')
            ->assertStatus(403);

        $this->actingAs($this->kasir(), 'sanctum')
            ->getJson('/api/v1/exports/stock/pdf')
            ->assertStatus(403);
    }

    // ── 20. Laporan stok keluar: filter tanggal bekerja ──────────────────

    public function test_laporan_stok_keluar_filter_tanggal_bekerja(): void
    {
        $user = $this->gudang();
        $p = $this->productWithStock(20);
        $this->confirmStockOut($user, $p, 5);

        $today = now()->toDateString();
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/reports/stock-out?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $future = now()->addDays(10)->toDateString();
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/reports/stock-out?date_from={$future}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
