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
    <h1>Laporan Pergerakan Stok</h1>
    <div class="meta">Dicetak: {{ now()->format('Y-m-d H:i') }}</div>
    <table>
        <thead>
            <tr>
                <th>Tanggal</th><th>Kode</th><th>Nama</th><th>Jenis</th>
                <th>Sat. Transaksi</th><th>Jml Dasar</th>
                <th>Stok Sebelum</th><th>Stok Sesudah</th>
                <th>Alasan</th><th>No. Transaksi</th><th>Pengguna</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($movements as $m)
            <tr>
                <td>{{ $m->created_at?->format('Y-m-d H:i') }}</td>
                <td>{{ $m->product?->code }}</td>
                <td>{{ $m->product?->name }}</td>
                <td>{{ $m->movement_type }}</td>
                <td>{{ $m->unit_name_snapshot ?? $m->product?->unit ?? '-' }}</td>
                <td>{{ abs((float) ($m->quantity_base ?? $m->quantity)) }} {{ $m->product?->unit }}</td>
                <td>{{ $m->stock_before }}</td>
                <td>{{ $m->stock_after }}</td>
                <td>{{ $m->reason ?? '-' }}</td>
                <td>{{ $m->source?->transaction_number ?? '-' }}</td>
                <td>{{ $m->user?->name ?? '-' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
