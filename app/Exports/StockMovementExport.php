<?php

namespace App\Exports;

use App\Models\StockMovement;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class StockMovementExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly ?string $dateFrom = null,
        private readonly ?string $dateTo = null,
        private readonly ?int $productId = null,
        private readonly ?int $categoryId = null,
        private readonly ?string $movementType = null,
        private readonly ?int $userId = null,
    ) {}

    public function view(): View
    {
        $query = StockMovement::with(['product.category', 'user:id,name', 'source'])
            ->orderByDesc('created_at');

        if ($this->dateFrom) {
            $query->whereDate('created_at', '>=', $this->dateFrom);
        }
        if ($this->dateTo) {
            $query->whereDate('created_at', '<=', $this->dateTo);
        }
        if ($this->productId) {
            $query->where('product_id', $this->productId);
        }
        if ($this->categoryId) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', $this->categoryId));
        }
        if ($this->movementType) {
            $query->where('movement_type', $this->movementType);
        }
        if ($this->userId) {
            $query->where('user_id', $this->userId);
        }

        return view('exports.stock-movement-report', [
            'movements' => $query->get(),
        ]);
    }
}
