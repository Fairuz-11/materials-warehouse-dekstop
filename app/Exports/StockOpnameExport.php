<?php

namespace App\Exports;

use App\Models\StockOpname;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class StockOpnameExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly ?string $dateFrom = null,
        private readonly ?string $dateTo = null,
        private readonly ?string $status = null,
        private readonly ?int $userId = null,
        private readonly ?int $productId = null,
    ) {}

    public function view(): View
    {
        $query = StockOpname::with(['createdBy:id,name', 'confirmedBy:id,name', 'items.product:id,code,name,unit'])
            ->withCount('items')
            ->orderByDesc('opname_date');

        if ($this->dateFrom) {
            $query->whereDate('opname_date', '>=', $this->dateFrom);
        }
        if ($this->dateTo) {
            $query->whereDate('opname_date', '<=', $this->dateTo);
        }
        if ($this->status) {
            $query->where('status', $this->status);
        }
        if ($this->userId) {
            $query->where('created_by', $this->userId);
        }
        if ($this->productId) {
            $query->whereHas('items', fn ($q) => $q->where('product_id', $this->productId));
        }

        return view('exports.stock-opname-report', [
            'opnames' => $query->get(),
        ]);
    }
}
