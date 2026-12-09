<?php

namespace App\Exports;

use App\Models\Sale;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class SaleExport implements FromView, ShouldAutoSize
{
    public function __construct(
        private readonly ?string $dateFrom = null,
        private readonly ?string $dateTo = null,
        private readonly ?int $cashierId = null,
        private readonly bool $includeCancelled = false,
    ) {}

    public function view(): View
    {
        $query = Sale::with(['cashier:id,name', 'cancelledBy:id,name', 'items.product:id,code,name,unit'])
            ->withCount('items')
            ->orderByDesc('created_at');

        if ($this->dateFrom) {
            $query->whereDate('created_at', '>=', $this->dateFrom);
        }
        if ($this->dateTo) {
            $query->whereDate('created_at', '<=', $this->dateTo);
        }
        if ($this->cashierId) {
            $query->where('cashier_id', $this->cashierId);
        }
        if (! $this->includeCancelled) {
            $query->whereNull('cancelled_at');
        }

        return view('exports.sale-report', [
            'sales' => $query->get(),
        ]);
    }
}
