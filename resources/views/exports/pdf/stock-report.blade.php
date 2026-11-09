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
    <h1>Laporan Stok Saat Ini</h1>
    <div class="meta">Dicetak: {{ now()->format('Y-m-d H:i') }}</div>
    <table>
        <thead>
            <tr>
                <th>Kode</th><th>Nama</th><th>Kategori</th><th>Satuan</th>
                <th>Stok</th><th>Min. Stok</th><th>Kondisi</th>
                <th>Harga Beli</th><th>Harga Jual</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($products as $product)
                @php
                    $condition = 'normal';
                    if ((float) $product->current_stock === 0.0) $condition = 'stok habis';
                    elseif ((float) $product->current_stock > 0 && bccomp((string) $product->current_stock, (string) $product->min_stock, 3) <= 0) $condition = 'stok menipis';
                @endphp
                <tr>
                    <td>{{ $product->code }}</td>
                    <td>{{ $product->name }}</td>
                    <td>{{ $product->category?->name }}</td>
                    <td>{{ $product->unit }}</td>
                    <td>{{ $product->current_stock }}</td>
                    <td>{{ $product->min_stock }}</td>
                    <td>{{ $condition }}</td>
                    <td>{{ $product->purchase_price ?? '-' }}</td>
                    <td>{{ $product->selling_price ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
