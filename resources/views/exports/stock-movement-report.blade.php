<table>
    <thead>
        <tr>
            <th>Tanggal</th>
            <th>Kode Barang</th>
            <th>Nama Barang</th>
            <th>Jenis Pergerakan</th>
            <th>Sat. Transaksi</th>
            <th>Jml Dasar (Sat. Dasar)</th>
            <th>Stok Sebelum</th>
            <th>Stok Sesudah</th>
            <th>Alasan</th>
            <th>Sumber Transaksi</th>
            <th>Pengguna</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($movements as $movement)
            <tr>
                <td>{{ $movement->created_at?->format('Y-m-d H:i') }}</td>
                <td>{{ $movement->product?->code }}</td>
                <td>{{ $movement->product?->name }}</td>
                <td>{{ $movement->movement_type }}</td>
                <td>{{ $movement->unit_name_snapshot ?? $movement->product?->unit ?? '-' }}</td>
                <td>{{ abs((float) ($movement->quantity_base ?? $movement->quantity)) }} {{ $movement->product?->unit }}</td>
                <td>{{ $movement->stock_before }}</td>
                <td>{{ $movement->stock_after }}</td>
                <td>{{ $movement->reason ?? '-' }}</td>
                <td>{{ $movement->source?->transaction_number ?? '-' }}</td>
                <td>{{ $movement->user?->name ?? '-' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
