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
    <h1>Laporan Stock Opname</h1>
    <div class="meta">Dicetak: {{ now()->format('Y-m-d H:i') }}</div>
    <table>
        <thead>
            <tr>
                <th>No. Opname</th><th>Tanggal</th><th>Status</th><th>Catatan</th>
                <th>Kode</th><th>Nama</th>
                <th>Stok Sistem</th><th>Stok Fisik</th><th>Selisih</th>
                <th>Alasan</th><th>Dibuat Oleh</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($opnames as $opname)
                @foreach ($opname->items as $item)
                <tr>
                    <td>{{ $opname->opname_number }}</td>
                    <td>{{ $opname->opname_date?->format('Y-m-d') }}</td>
                    <td>{{ $opname->status }}</td>
                    <td>{{ $opname->note ?? '-' }}</td>
                    <td>{{ $item->product?->code }}</td>
                    <td>{{ $item->product?->name }}</td>
                    <td>{{ $item->system_stock }}</td>
                    <td>{{ $item->physical_stock ?? '-' }}</td>
                    <td>{{ $item->difference ?? '-' }}</td>
                    <td>{{ $item->difference_reason ?? '-' }}</td>
                    <td>{{ $opname->createdBy?->name ?? '-' }}</td>
                </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</body>
</html>
