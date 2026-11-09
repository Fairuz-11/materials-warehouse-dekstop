<?php

namespace App\Exports;

use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class StockOutExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly ?string $dateFrom = null,
        private readonly ?string $dateTo = null,
        private readonly ?int $productId = null,
        private readonly ?int $categoryId = null,
        private readonly ?int $userId = null,
    ) {}

    public function view(): View
    {
        $query = StockTransactionItem::with([
            'product.category:id,name',
            'stockTransaction.createdBy:id,name',
        ])->whereHas('stockTransaction', function ($q) {
            $q->where('type', StockTransaction::TYPE_OUT)
                ->where('status', StockTransaction::STATUS_CONFIRMED);

            if ($this->dateFrom) {
                $q->whereDate('transaction_date', '>=', $this->dateFrom);
            }
            if ($this->dateTo) {
                $q->whereDate('transaction_date', '<=', $this->dateTo);
            }
            if ($this->userId) {
                $q->where('confirmed_by', $this->userId);
            }
        });

        if ($this->productId) {
            $query->where('product_id', $this->productId);
        }
        if ($this->categoryId) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', $this->categoryId));
        }

        return view('exports.stock-out-report', [
            'items' => $query->orderByDesc('id')->get(),
        ]);
    }
}
