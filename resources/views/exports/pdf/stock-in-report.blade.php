<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: sans-serif; font-size: 10px; }
        h1 { font-size: 16px; margin-bottom: 5px; }
        .meta { color: #666; margin-bottom: 15px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ddd; padding: 4px 6px; text-align: left; }
        th { background: #f5f5f5; font-weight: bold; }
    </style>
</head>
<body>
    <h1>Laporan Stok Masuk</h1>
    <div class="meta">Dicetak: {{ now()->format('Y-m-d H:i') }}</div>
    <table>
        <thead>
            <tr>
                <th>No. Transaksi</th><th>Tanggal</th><th>Kode</th><th>Nama</th>
                <th>Kategori</th><th>Sat. Transaksi</th><th>Jml Transaksi</th><th>Jml Dasar</th>
                <th>Harga Beli</th><th>Total</th><th>Alasan</th><th>User</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
            <tr>
                <td>{{ $item->stockTransaction?->transaction_number }}</td>
                <td>{{ $item->stockTransaction?->transaction_date?->format('Y-m-d') }}</td>
                <td>{{ $item->product?->code }}</td>
                <td>{{ $item->product?->name }}</td>
                <td>{{ $item->product?->category?->name }}</td>
                <td>{{ $item->unit_name_snapshot ?? $item->product?->unit }}</td>
                <td>{{ $item->quantity }} {{ $item->unit_name_snapshot ?? $item->product?->unit }}</td>
                <td>{{ $item->quantity_base ?? $item->quantity }} {{ $item->product?->unit }}</td>
                <td>{{ $item->purchase_price ?? '-' }}</td>
                <td>{{ $item->total_purchase ?? '-' }}</td>
                <td>{{ $item->stockTransaction?->reason ?? '-' }}</td>
                <td>{{ $item->stockTransaction?->createdBy?->name ?? '-' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
