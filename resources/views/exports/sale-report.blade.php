<table>
    <thead>
        <tr>
            <th>No. Penjualan</th>
            <th>Tanggal</th>
            <th>Kasir</th>
            <th>Jumlah Item</th>
            <th>Total (Rp)</th>
            <th>Dibayar (Rp)</th>
            <th>Kembalian (Rp)</th>
            <th>Catatan</th>
            <th>Status</th>
            <th>Dibatalkan Oleh</th>
            <th>Waktu Pembatalan</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($sales as $sale)
            <tr>
                <td>{{ $sale->sale_number }}</td>
                <td>{{ $sale->created_at?->format('Y-m-d H:i') }}</td>
                <td>{{ $sale->cashier?->name ?? '-' }}</td>
                <td>{{ $sale->items_count }}</td>
                <td>{{ number_format($sale->total_amount, 2, '.', '') }}</td>
                <td>{{ $sale->amount_paid !== null ? number_format($sale->amount_paid, 2, '.', '') : '-' }}</td>
                <td>{{ $sale->change_amount !== null ? number_format($sale->change_amount, 2, '.', '') : '-' }}</td>
                <td>{{ $sale->note ?? '-' }}</td>
                <td>{{ $sale->cancelled_at ? 'Dibatalkan' : 'Aktif' }}</td>
                <td>{{ $sale->cancelledBy?->name ?? '-' }}</td>
                <td>{{ $sale->cancelled_at?->format('Y-m-d H:i') ?? '-' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
