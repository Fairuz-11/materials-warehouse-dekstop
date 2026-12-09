<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\SaleExport;
use App\Exports\StockInExport;
use App\Exports\StockMovementExport;
use App\Exports\StockOpnameExport;
use App\Exports\StockOutExport;
use App\Exports\StockReportExport;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export endpoints for all reports — Excel (.xlsx) and PDF (.pdf).
 *
 * Each report has two endpoints:
 *   GET /api/v1/exports/{report}/excel
 *   GET /api/v1/exports/{report}/pdf
 *
 * Both use the same filters as the corresponding report endpoint.
 * Export never modifies the database — all queries are read-only.
 */
class ExportController extends Controller
{
    private function validateReport(Request $request, string $report): array
    {
        $rules = match ($report) {
            'stock' => [
                'category_id' => ['sometimes', 'integer'],
                'product_id' => ['sometimes', 'integer'],
                'stock_condition' => ['sometimes', 'string', 'in:normal,low_stock,out_of_stock'],
                'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            ],
            'stock-movements' => [
                'date_from' => ['sometimes', 'date'],
                'date_to' => ['sometimes', 'date'],
                'product_id' => ['sometimes', 'integer'],
                'category_id' => ['sometimes', 'integer'],
                'movement_type' => ['sometimes', 'string', 'in:stock_in,stock_out,stock_opname,correction,sale,sale_void'],
                'user_id' => ['sometimes', 'integer'],
            ],
            'stock-in', 'stock-out' => [
                'date_from' => ['sometimes', 'date'],
                'date_to' => ['sometimes', 'date'],
                'product_id' => ['sometimes', 'integer'],
                'category_id' => ['sometimes', 'integer'],
                'user_id' => ['sometimes', 'integer'],
            ],
            'stock-opnames' => [
                'date_from' => ['sometimes', 'date'],
                'date_to' => ['sometimes', 'date'],
                'status' => ['sometimes', 'string', 'in:draft,confirmed,cancelled'],
                'user_id' => ['sometimes', 'integer'],
                'product_id' => ['sometimes', 'integer'],
            ],
            'sales' => [
                'date_from' => ['sometimes', 'date'],
                'date_to' => ['sometimes', 'date'],
                'cashier_id' => ['sometimes', 'integer'],
                'include_cancelled' => ['sometimes', 'boolean'],
            ],
            default => [],
        };

        $request->validate($rules);

        return $request->only(array_keys($rules));
    }

    private function fileName(string $report, string $ext): string
    {
        $name = str_replace('-', '_', $report);

        return "laporan_{$name}_".now()->format('Y-m-d').".{$ext}";
    }

    // ── Excel exports ─────────────────────────────────────────────────────

    public function stockExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'stock');

        return Excel::download(
            new StockReportExport(
                categoryId: $filters['category_id'] ?? null,
                productId: $filters['product_id'] ?? null,
                stockCondition: $filters['stock_condition'] ?? null,
                search: $filters['search'] ?? null,
            ),
            $this->fileName('stock', 'xlsx'),
        );
    }

    public function stockMovementsExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'stock-movements');

        return Excel::download(
            new StockMovementExport(
                dateFrom: $filters['date_from'] ?? null,
                dateTo: $filters['date_to'] ?? null,
                productId: $filters['product_id'] ?? null,
                categoryId: $filters['category_id'] ?? null,
                movementType: $filters['movement_type'] ?? null,
                userId: $filters['user_id'] ?? null,
            ),
            $this->fileName('stock-movements', 'xlsx'),
        );
    }

    public function stockInExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'stock-in');

        return Excel::download(
            new StockInExport(
                dateFrom: $filters['date_from'] ?? null,
                dateTo: $filters['date_to'] ?? null,
                productId: $filters['product_id'] ?? null,
                categoryId: $filters['category_id'] ?? null,
                userId: $filters['user_id'] ?? null,
            ),
            $this->fileName('stock-in', 'xlsx'),
        );
    }

    public function stockOutExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'stock-out');

        return Excel::download(
            new StockOutExport(
                dateFrom: $filters['date_from'] ?? null,
                dateTo: $filters['date_to'] ?? null,
                productId: $filters['product_id'] ?? null,
                categoryId: $filters['category_id'] ?? null,
                userId: $filters['user_id'] ?? null,
            ),
            $this->fileName('stock-out', 'xlsx'),
        );
    }

    public function stockOpnamesExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'stock-opnames');

        return Excel::download(
            new StockOpnameExport(
                dateFrom: $filters['date_from'] ?? null,
                dateTo: $filters['date_to'] ?? null,
                status: $filters['status'] ?? null,
                userId: $filters['user_id'] ?? null,
                productId: $filters['product_id'] ?? null,
            ),
            $this->fileName('stock-opnames', 'xlsx'),
        );
    }

    public function salesExcel(Request $request): BinaryFileResponse
    {
        $filters = $this->validateReport($request, 'sales');

        return Excel::download(
            new SaleExport(
                dateFrom: $filters['date_from'] ?? null,
                dateTo: $filters['date_to'] ?? null,
                cashierId: isset($filters['cashier_id']) ? (int) $filters['cashier_id'] : null,
                includeCancelled: (bool) ($filters['include_cancelled'] ?? false),
            ),
            $this->fileName('sales', 'xlsx'),
        );
    }

    // ── PDF exports ───────────────────────────────────────────────────────

    private function generatePdf(string $view, array $data): StreamedResponse
    {
        $html = view($view, $data)->render();
        $dompdf = new Dompdf;
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $fileName = $data['fileName'] ?? 'laporan.pdf';

        return response()->streamDownload(function () use ($dompdf) {
            echo $dompdf->output();
        }, $fileName, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function stockPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'stock');

        $query = Product::with('category:id,name')->active()->orderBy('name');
        if ($filters['category_id'] ?? null) {
            $query->where('category_id', (int) $filters['category_id']);
        }
        if ($filters['product_id'] ?? null) {
            $query->where('id', (int) $filters['product_id']);
        }
        if ($filters['search'] ?? null) {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%");
            });
        }
        match ($filters['stock_condition'] ?? null) {
            'low_stock' => $query->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'min_stock'),
            'out_of_stock' => $query->where('current_stock', 0),
            'normal' => $query->whereColumn('current_stock', '>', 'min_stock'),
            default => null,
        };

        return $this->generatePdf('exports.pdf.stock-report', [
            'products' => $query->get(),
            'fileName' => $this->fileName('stock', 'pdf'),
        ]);
    }

    public function stockMovementsPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'stock-movements');

        $query = StockMovement::with(['product.category', 'user:id,name', 'source'])->orderByDesc('created_at');
        if ($filters['date_from'] ?? null) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if ($filters['date_to'] ?? null) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
        if ($filters['product_id'] ?? null) {
            $query->where('product_id', (int) $filters['product_id']);
        }
        if ($filters['category_id'] ?? null) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', (int) $filters['category_id']));
        }
        if ($filters['movement_type'] ?? null) {
            $query->where('movement_type', $filters['movement_type']);
        }
        if ($filters['user_id'] ?? null) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        return $this->generatePdf('exports.pdf.stock-movement-report', [
            'movements' => $query->get(),
            'fileName' => $this->fileName('stock-movements', 'pdf'),
        ]);
    }

    public function stockInPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'stock-in');

        $items = $this->getStockTxItems(StockTransaction::TYPE_IN, $filters);

        return $this->generatePdf('exports.pdf.stock-in-report', [
            'items' => $items,
            'fileName' => $this->fileName('stock-in', 'pdf'),
        ]);
    }

    public function stockOutPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'stock-out');

        $items = $this->getStockTxItems(StockTransaction::TYPE_OUT, $filters);

        return $this->generatePdf('exports.pdf.stock-out-report', [
            'items' => $items,
            'fileName' => $this->fileName('stock-out', 'pdf'),
        ]);
    }

    public function stockOpnamesPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'stock-opnames');

        $query = StockOpname::with(['createdBy:id,name', 'confirmedBy:id,name', 'items.product:id,code,name,unit'])
            ->withCount('items')->orderByDesc('opname_date');
        if ($filters['date_from'] ?? null) {
            $query->whereDate('opname_date', '>=', $filters['date_from']);
        }
        if ($filters['date_to'] ?? null) {
            $query->whereDate('opname_date', '<=', $filters['date_to']);
        }
        if ($filters['status'] ?? null) {
            $query->where('status', $filters['status']);
        }
        if ($filters['user_id'] ?? null) {
            $query->where('created_by', (int) $filters['user_id']);
        }
        if ($filters['product_id'] ?? null) {
            $query->whereHas('items', fn ($q) => $q->where('product_id', (int) $filters['product_id']));
        }

        return $this->generatePdf('exports.pdf.stock-opname-report', [
            'opnames' => $query->get(),
            'fileName' => $this->fileName('stock-opnames', 'pdf'),
        ]);
    }

    public function salesPdf(Request $request): StreamedResponse
    {
        $filters = $this->validateReport($request, 'sales');

        $query = Sale::with(['cashier:id,name', 'cancelledBy:id,name'])
            ->withCount('items')
            ->orderByDesc('created_at');

        if ($filters['date_from'] ?? null) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if ($filters['date_to'] ?? null) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
        if (isset($filters['cashier_id'])) {
            $query->where('cashier_id', (int) $filters['cashier_id']);
        }
        if (! ($filters['include_cancelled'] ?? false)) {
            $query->whereNull('cancelled_at');
        }

        return $this->generatePdf('exports.pdf.sale-report', [
            'sales' => $query->get(),
            'fileName' => $this->fileName('sales', 'pdf'),
        ]);
    }

    private function getStockTxItems(string $type, array $filters)
    {
        $query = StockTransactionItem::with([
            'product.category:id,name',
            'stockTransaction.createdBy:id,name',
        ])->whereHas('stockTransaction', function ($q) use ($type, $filters) {
            $q->where('type', $type)->where('status', StockTransaction::STATUS_CONFIRMED);
            if ($filters['date_from'] ?? null) {
                $q->whereDate('transaction_date', '>=', $filters['date_from']);
            }
            if ($filters['date_to'] ?? null) {
                $q->whereDate('transaction_date', '<=', $filters['date_to']);
            }
            if ($filters['user_id'] ?? null) {
                $q->where('confirmed_by', (int) $filters['user_id']);
            }
        });

        if ($filters['product_id'] ?? null) {
            $query->where('product_id', (int) $filters['product_id']);
        }
        if ($filters['category_id'] ?? null) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', (int) $filters['category_id']));
        }

        return $query->orderByDesc('id')->get();
    }
}
