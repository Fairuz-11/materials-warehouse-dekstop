<?php

namespace App\Exports;

use App\Models\Product;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class StockReportExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly ?int $categoryId = null,
        private readonly ?int $productId = null,
        private readonly ?string $stockCondition = null,
        private readonly ?string $search = null,
    ) {}

    public function view(): View
    {
        $query = Product::with('category:id,name')
            ->active()
            ->orderBy('name');

        if ($this->categoryId) {
            $query->where('category_id', $this->categoryId);
        }
        if ($this->productId) {
            $query->where('id', $this->productId);
        }
        if ($this->search) {
            $query->where(function ($q) {
                $q->where('name', 'like', "%{$this->search}%")
                    ->orWhere('code', 'like', "%{$this->search}%");
            });
        }

        match ($this->stockCondition) {
            'low_stock' => $query->where('current_stock', '>', 0)->whereColumn('current_stock', '<=', 'min_stock'),
            'out_of_stock' => $query->where('current_stock', 0),
            'normal' => $query->whereColumn('current_stock', '>', 'min_stock'),
            default => null,
        };

        return view('exports.stock-report', [
            'products' => $query->get(),
        ]);
    }
}
