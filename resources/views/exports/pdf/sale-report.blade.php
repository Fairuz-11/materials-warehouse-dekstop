<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; }
        h2 { text-align: center; margin-bottom: 8px; }
        p.subtitle { text-align: center; color: #555; margin-top: 0; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; }
        th { background-color: #f0f0f0; font-weight: bold; }
        tr:nth-child(even) { background-color: #f9f9f9; }
        .cancelled { color: #cc0000; }
        .active { color: #007700; }
        .text-right { text-align: right; }
    </style>
</head>
<body>
    <h2>Laporan Penjualan</h2>
    <p class="subtitle">Dicetak pada: {{ now()->format('d/m/Y H:i') }}</p>

    <table>
        <thead>
            <tr>
                <th>No. Penjualan</th>
                <th>Tanggal</th>
                <th>Kasir</th>
                <th>Item</th>
                <th>Detail (Satuan Transaksi)</th>
                <th class="text-right">Total (Rp)</th>
                <th class="text-right">Dibayar (Rp)</th>
                <th class="text-right">Kembalian (Rp)</th>
                <th>Catatan</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sales as $sale)
                <tr>
                    <td>{{ $sale->sale_number }}</td>
                    <td>{{ $sale->created_at?->format('d/m/Y H:i') }}</td>
                    <td>{{ $sale->cashier?->name ?? '-' }}</td>
                    <td class="text-right">{{ $sale->items_count }}</td>
                    <td>
                        @foreach ($sale->items as $item)
                            {{ rtrim(rtrim($item->quantity, '0'), '.') }} {{ $item->unit_name_snapshot ?? $item->product?->unit }}
                            @if ($item->quantity_base !== null && (float) $item->quantity_base !== (float) $item->quantity)
                                ({{ rtrim(rtrim($item->quantity_base, '0'), '.') }} {{ $item->product?->unit }})
                            @endif
                            {{ $loop->last ? '' : '; ' }}
                        @endforeach
                    </td>
                    <td class="text-right">{{ number_format($sale->total_amount, 0, ',', '.') }}</td>
                    <td class="text-right">
                        {{ $sale->amount_paid !== null ? number_format($sale->amount_paid, 0, ',', '.') : '-' }}
                    </td>
                    <td class="text-right">
                        {{ $sale->change_amount !== null ? number_format($sale->change_amount, 0, ',', '.') : '-' }}
                    </td>
                    <td>{{ $sale->note ?? '-' }}</td>
                    <td class="{{ $sale->cancelled_at ? 'cancelled' : 'active' }}">
                        {{ $sale->cancelled_at ? 'Dibatalkan' : 'Aktif' }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
