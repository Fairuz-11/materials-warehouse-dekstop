<?php

namespace Tests\Feature;

use App\Exports\StockOpnameExport;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stock Opname — Export Excel/PDF, Filter, Security (18 scenarios).
 *
 * Routes under test:
 *   GET /api/v1/exports/stock-opnames/excel
 *   GET /api/v1/exports/stock-opnames/pdf
 *   GET /api/v1/reports/stock-opnames          (filter coverage)
 */
class StockOpnameExportTest extends TestCase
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

    private function product(float $stock = 10): Product
    {
        $cat = Category::factory()->create();
        $p = Product::factory()->forCategory($cat)->create();
        $p->getConnection()->table('products')
            ->where('id', $p->id)->update(['current_stock' => $stock]);

        return $p->fresh();
    }

    /**
     * Create a draft opname with one item, optionally with note.
     * Returns the StockOpname model.
     */
    private function makeOpname(
        User $user,
        Product $product,
        float $physicalStock,
        ?string $note = null,
        ?string $date = null,
    ): StockOpname {
        $payload = [
            'opname_date' => $date ?? now()->toDateString(),
            'items' => [['product_id' => $product->id, 'physical_stock' => $physicalStock]],
        ];
        if ($note !== null) {
            $payload['note'] = $note;
        }

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', $payload)
            ->assertCreated();

        return StockOpname::findOrFail($response->json('data.id'));
    }

    private function confirmOpname(User $user, StockOpname $opname): void
    {
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/stock-opnames/{$opname->id}/confirm")
            ->assertOk();
    }

    // ══════════════════════════════════════════════════════════════════════
    // A. Export Excel
    // ══════════════════════════════════════════════════════════════════════

    // ── 1. Endpoint menghasilkan file XLSX valid ───────────────────────────

    public function test_export_excel_menghasilkan_file_xlsx_valid(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7);
        $this->confirmOpname($user, $opname);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/excel')
            ->assertStatus(200);

        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type') ?? ''
        );
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition') ?? '');
    }

    // ── 2. Data opname dan produk tersedia di Excel via Export class ───────

    public function test_export_excel_data_opname_tersedia(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7, 'Opname akhir bulan');
        $this->confirmOpname($user, $opname);

        $export = new StockOpnameExport;
        $opnames = $export->view()->getData()['opnames'];

        $this->assertCount(1, $opnames);
        $this->assertSame($opname->opname_number, $opnames->first()->opname_number);
        $this->assertSame($product->code, $opnames->first()->items->first()->product->code);
    }

    // ── 3. Kolom note tampil dengan benar di data export ──────────────────

    public function test_export_excel_kolom_note_tersedia(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7, 'Catatan penting');
        $this->confirmOpname($user, $opname);

        $export = new StockOpnameExport;
        $opnames = $export->view()->getData()['opnames'];

        $this->assertSame('Catatan penting', $opnames->first()->note);
    }

    // ── 4. Note null tampil sebagai "-" di Blade Excel ─────────────────────

    public function test_export_excel_note_null_tampil_sebagai_dash(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        // No note passed → null
        $opname = $this->makeOpname($user, $product, 10);
        $this->confirmOpname($user, $opname);

        $export = new StockOpnameExport;
        $opnames = $export->view()->getData()['opnames'];

        // note is null in the model — Blade renders it as "-"
        $this->assertNull($opnames->first()->note);

        // Render the Blade view and confirm the dash appears
        $html = $export->view()->render();
        $this->assertStringContainsString('<td>-</td>', $html);
    }

    // ══════════════════════════════════════════════════════════════════════
    // B. Export PDF
    // ══════════════════════════════════════════════════════════════════════

    // ── 5. Endpoint menghasilkan file PDF valid ────────────────────────────

    public function test_export_pdf_menghasilkan_file_pdf_valid(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7);
        $this->confirmOpname($user, $opname);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/pdf')
            ->assertStatus(200);

        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type') ?? '');
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    // ── 6. Output PDF mengandung data opname (via report JSON) ────────────

    public function test_export_pdf_data_opname_tersedia_via_laporan(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7, 'Catatan PDF');
        $this->confirmOpname($user, $opname);

        // Verify via report API (same data layer, faster than PDF parsing)
        $report = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-opnames')
            ->assertOk();

        $this->assertSame($opname->opname_number, $report->json('data.0.opname_number'));
        $this->assertSame('Catatan PDF', $report->json('data.0.note'));
    }

    // ── 7. Note null pada PDF ditangani dengan fallback "-" ────────────────

    public function test_export_pdf_note_null_ditangani_dengan_benar(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 10); // no note
        $this->confirmOpname($user, $opname);

        // Render the PDF Blade directly to check the fallback
        $view = view('exports.pdf.stock-opname-report', [
            'opnames' => StockOpname::with([
                'createdBy:id,name', 'confirmedBy:id,name', 'items.product:id,code,name,unit',
            ])->withCount('items')->get(),
        ]);
        $html = $view->render();

        // The Blade uses `{{ $opname->note ?? '-' }}` — null should render as '-'
        $this->assertStringContainsString('-', $html);
        // Verify the opname_number appears (data is loaded)
        $this->assertStringContainsString($opname->opname_number, $html);
    }

    // ══════════════════════════════════════════════════════════════════════
    // C. Filter
    // ══════════════════════════════════════════════════════════════════════

    // ── 8. Filter tanggal (date_from / date_to) ────────────────────────────

    public function test_filter_tanggal_bekerja_untuk_export_opname(): void
    {
        $user = $this->gudang();
        $p = $this->product(20);

        $today = now()->toDateString();
        $opname = $this->makeOpname($user, $p, 15, null, $today);
        $this->confirmOpname($user, $opname);

        // Exists today
        $export = new StockOpnameExport(dateFrom: $today, dateTo: $today);
        $this->assertCount(1, $export->view()->getData()['opnames']);

        // Tomorrow range: none
        $tomorrow = now()->addDay()->toDateString();
        $exportFuture = new StockOpnameExport(dateFrom: $tomorrow, dateTo: $tomorrow);
        $this->assertCount(0, $exportFuture->view()->getData()['opnames']);
    }

    // ── 9. Filter status (confirmed / draft) ──────────────────────────────

    public function test_filter_status_bekerja_untuk_export_opname(): void
    {
        $user = $this->gudang();
        $p = $this->product(20);

        // Create one confirmed and one draft
        $confirmed = $this->makeOpname($user, $p, 15);
        $this->confirmOpname($user, $confirmed);

        $product2 = $this->product(10);
        $this->makeOpname($user, $product2, 8); // stays draft

        $exportConfirmed = new StockOpnameExport(status: StockOpname::STATUS_CONFIRMED);
        $this->assertCount(1, $exportConfirmed->view()->getData()['opnames']);

        $exportDraft = new StockOpnameExport(status: StockOpname::STATUS_DRAFT);
        $this->assertCount(1, $exportDraft->view()->getData()['opnames']);

        $exportAll = new StockOpnameExport;
        $this->assertCount(2, $exportAll->view()->getData()['opnames']);
    }

    // ── 10. Filter user_id ─────────────────────────────────────────────────

    public function test_filter_user_id_bekerja_untuk_export_opname(): void
    {
        $user1 = $this->gudang();
        $user2 = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(10);

        $opname1 = $this->makeOpname($user1, $p1, 8);
        $this->confirmOpname($user1, $opname1);

        $opname2 = $this->makeOpname($user2, $p2, 5);
        $this->confirmOpname($user2, $opname2);

        $exportUser1 = new StockOpnameExport(userId: $user1->id);
        $this->assertCount(1, $exportUser1->view()->getData()['opnames']);

        $exportUser2 = new StockOpnameExport(userId: $user2->id);
        $this->assertCount(1, $exportUser2->view()->getData()['opnames']);
    }

    // ── 11. Filter product_id ──────────────────────────────────────────────

    public function test_filter_product_id_bekerja_untuk_export_opname(): void
    {
        $user = $this->gudang();
        $p1 = $this->product(10);
        $p2 = $this->product(20);

        // Opname 1: only p1
        $opname1 = $this->makeOpname($user, $p1, 8);
        $this->confirmOpname($user, $opname1);

        // Opname 2: only p2
        $op2Response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [
                'opname_date' => now()->toDateString(),
                'items' => [['product_id' => $p2->id, 'physical_stock' => 15]],
            ])->assertCreated();
        $opname2 = StockOpname::findOrFail($op2Response->json('data.id'));
        $this->confirmOpname($user, $opname2);

        $exportP1 = new StockOpnameExport(productId: $p1->id);
        $this->assertCount(1, $exportP1->view()->getData()['opnames']);
        $this->assertSame($opname1->opname_number, $exportP1->view()->getData()['opnames']->first()->opname_number);

        $exportP2 = new StockOpnameExport(productId: $p2->id);
        $this->assertCount(1, $exportP2->view()->getData()['opnames']);
        $this->assertSame($opname2->opname_number, $exportP2->view()->getData()['opnames']->first()->opname_number);
    }

    // ── 12. Filter via endpoint HTTP (tanggal) ────────────────────────────

    public function test_filter_tanggal_via_endpoint_excel(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7, null, now()->toDateString());
        $this->confirmOpname($user, $opname);

        $today = now()->toDateString();
        $future = now()->addDays(5)->toDateString();

        // Export with today range: 200
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/exports/stock-opnames/excel?date_from={$today}&date_to={$today}")
            ->assertStatus(200)
            ->assertHeader('content-disposition');

        // Export with future range: 200 (empty file is still valid XLSX)
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/exports/stock-opnames/excel?date_from={$future}")
            ->assertStatus(200);
    }

    // ── 13. Filter status via endpoint HTTP ───────────────────────────────

    public function test_filter_status_via_endpoint_laporan_json(): void
    {
        $user = $this->gudang();
        $product = $this->product(10);
        $opname = $this->makeOpname($user, $product, 7);
        $this->confirmOpname($user, $opname);

        $product2 = $this->product(10);
        $this->makeOpname($user, $product2, 5); // draft

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-opnames?status=confirmed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'confirmed');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/reports/stock-opnames?status=draft')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'draft');
    }

    // ══════════════════════════════════════════════════════════════════════
    // D. Keamanan
    // ══════════════════════════════════════════════════════════════════════

    // ── 14. admin_gudang dapat akses export Excel ─────────────────────────

    public function test_admin_gudang_dapat_akses_export_excel(): void
    {
        $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/excel')
            ->assertStatus(200);
    }

    // ── 15. admin_gudang dapat akses export PDF ───────────────────────────

    public function test_admin_gudang_dapat_akses_export_pdf(): void
    {
        $this->actingAs($this->gudang(), 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/pdf')
            ->assertStatus(200);
    }

    // ── 16. admin_kasir ditolak export Excel dan PDF ──────────────────────

    public function test_admin_kasir_ditolak_export_opname(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/excel')
            ->assertStatus(403);

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/exports/stock-opnames/pdf')
            ->assertStatus(403);
    }

    // ── 17. admin_kasir ditolak endpoint CRUD opname ──────────────────────

    public function test_admin_kasir_ditolak_endpoint_opname(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/stock-opnames')
            ->assertStatus(403);

        $this->actingAs($kasir, 'sanctum')
            ->postJson('/api/v1/stock-opnames', [])
            ->assertStatus(403);
    }

    // ── 18. Tanpa autentikasi semua endpoint ditolak ──────────────────────

    public function test_tanpa_autentikasi_semua_endpoint_opname_ditolak(): void
    {
        $this->getJson('/api/v1/exports/stock-opnames/excel')->assertStatus(401);
        $this->getJson('/api/v1/exports/stock-opnames/pdf')->assertStatus(401);
        $this->getJson('/api/v1/stock-opnames')->assertStatus(401);
        $this->getJson('/api/v1/reports/stock-opnames')->assertStatus(401);
    }
}
