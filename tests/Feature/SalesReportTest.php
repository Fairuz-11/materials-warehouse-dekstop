<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sales Report & Export API — 14 scenarios.
 *
 * Routes under test (admin_gudang only):
 *   GET /api/v1/reports/sales
 *   GET /api/v1/exports/sales/excel
 *   GET /api/v1/exports/sales/pdf
 */
class SalesReportTest extends TestCase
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

    private function productWithStock(float $stock, float $price = 50000): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create(['selling_price' => $price]);
        $p->getConnection()->table('products')->where('id', $p->id)->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    private function makeSale(User $kasir, Product $product, float $qty = 1): Sale
    {
        $response = $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/kasir/sales', [
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            ]);

        return Sale::find($response->json('sale.id'));
    }

    // ── 1. Laporan penjualan berhasil mengembalikan data ──────────────────

    public function test_laporan_penjualan_berhasil(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $this->makeSale($kasir, $product, 2);
        $this->makeSale($kasir, $product, 3);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta', 'links']);

        $this->assertSame(2, $response->json('meta.total'));
    }

    // ── 2. Laporan penjualan mengandung struktur yang benar ───────────────

    public function test_laporan_penjualan_struktur_response(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(10, 75000);

        $this->makeSale($kasir, $product, 2);

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'sale_number',
                    'cashier',
                    'total_amount',
                    'amount_paid',
                    'change_amount',
                    'items_count',
                    'is_cancelled',
                    'cancelled_at',
                    'created_at',
                ]],
            ]);
    }

    // ── 3. Filter tanggal bekerja dengan benar ────────────────────────────

    public function test_filter_tanggal(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $this->makeSale($kasir, $product, 1);

        // Filter ke hari ini — harus ada 1 penjualan
        $today = now()->format('Y-m-d');

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/reports/sales?date_from={$today}&date_to={$today}")
            ->assertOk();

        $this->assertSame(1, $response->json('meta.total'));

        // Filter ke kemarin — harus 0
        $yesterday = now()->subDay()->format('Y-m-d');

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/reports/sales?date_from={$yesterday}&date_to={$yesterday}")
            ->assertOk();

        $this->assertSame(0, $response->json('meta.total'));
    }

    // ── 4. Filter cashier_id bekerja ──────────────────────────────────────

    public function test_filter_cashier_id(): void
    {
        $gudang = $this->gudang();
        $kasir1 = $this->kasir();
        $kasir2 = $this->kasir();
        $product = $this->productWithStock(50);

        $this->makeSale($kasir1, $product, 1);
        $this->makeSale($kasir1, $product, 1);
        $this->makeSale($kasir2, $product, 1);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/reports/sales?cashier_id={$kasir1->id}")
            ->assertOk();

        $this->assertSame(2, $response->json('meta.total'));
    }

    // ── 5. Default tidak menyertakan penjualan yang dibatalkan ───────────

    public function test_default_tidak_termasuk_penjualan_dibatalkan(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $sale = $this->makeSale($kasir, $product, 2);
        $this->makeSale($kasir, $product, 1); // penjualan aktif kedua

        // Batalkan sale pertama
        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$sale->id}/cancel");

        // Tanpa filter — default hanya penjualan aktif
        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales')
            ->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertFalse($response->json('data.0.is_cancelled'));
    }

    // ── 6. include_cancelled=1 menyertakan semua ──────────────────────────

    public function test_include_cancelled_menyertakan_semua(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(50);

        $sale = $this->makeSale($kasir, $product, 2);
        $this->makeSale($kasir, $product, 1);

        $this->actingAs($kasir, 'sanctum')
            ->postJson("/api/v1/kasir/sales/{$sale->id}/cancel");

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales?include_cancelled=1')
            ->assertOk();

        $this->assertSame(2, $response->json('meta.total'));
    }

    // ── 7. admin_kasir tidak bisa akses laporan penjualan ─────────────────

    public function test_kasir_tidak_bisa_akses_laporan(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/reports/sales')
            ->assertStatus(403);
    }

    // ── 8. Tanpa auth ditolak ─────────────────────────────────────────────

    public function test_tanpa_auth_laporan_ditolak(): void
    {
        $this->getJson('/api/v1/reports/sales')->assertStatus(401);
    }

    // ── 9. Pagination bekerja ─────────────────────────────────────────────

    public function test_pagination_laporan_penjualan(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(100);

        for ($i = 0; $i < 5; $i++) {
            $this->makeSale($kasir, $product, 1);
        }

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales?per_page=2')
            ->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(5, $response->json('meta.total'));
        $this->assertSame(3, $response->json('meta.last_page'));
    }

    // ── 10. Export Excel diunduh ──────────────────────────────────────────

    public function test_export_excel_berhasil_diunduh(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $this->makeSale($kasir, $product, 1);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/exports/sales/excel')
            ->assertOk();

        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type') ?? ''
        );
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    // ── 11. Export Excel dengan filter cashier_id ─────────────────────────

    public function test_export_excel_filter_cashier_id(): void
    {
        $gudang = $this->gudang();
        $kasir1 = $this->kasir();
        $kasir2 = $this->kasir();
        $product = $this->productWithStock(50);

        $this->makeSale($kasir1, $product, 1);
        $this->makeSale($kasir2, $product, 1);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/exports/sales/excel?cashier_id={$kasir1->id}")
            ->assertOk();

        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    // ── 12. Export PDF berhasil diunduh ───────────────────────────────────

    public function test_export_pdf_berhasil_diunduh(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();
        $product = $this->productWithStock(10);

        $this->makeSale($kasir, $product, 1);

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/exports/sales/pdf')
            ->assertOk();

        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    // ── 13. Export kasir tidak bisa akses ─────────────────────────────────

    public function test_kasir_tidak_bisa_export(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/exports/sales/excel')
            ->assertStatus(403);

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/exports/sales/pdf')
            ->assertStatus(403);
    }

    // ── 14. Validasi filter yang tidak valid ditolak ──────────────────────

    public function test_validasi_filter_tidak_valid(): void
    {
        $gudang = $this->gudang();

        // date_to lebih awal dari date_from
        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales?date_from=2026-01-10&date_to=2026-01-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_to']);

        // cashier_id tidak ada di tabel users
        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/reports/sales?cashier_id=99999')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cashier_id']);
    }
}
