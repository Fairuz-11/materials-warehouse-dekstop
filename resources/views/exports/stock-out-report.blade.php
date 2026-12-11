<table>
    <thead>
        <tr>
            <th>Nomor Transaksi</th>
            <th>Tanggal</th>
            <th>Kode Barang</th>
            <th>Nama Barang</th>
            <th>Kategori</th>
            <th>Sat. Transaksi</th>
            <th>Jml Transaksi</th>
            <th>Jml Dasar (Sat. Dasar)</th>
            <th>Alasan</th>
            <th>Pengguna</th>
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
                <td>{{ abs((float) $item->quantity) }} {{ $item->unit_name_snapshot ?? $item->product?->unit }}</td>
                <td>{{ abs((float) ($item->quantity_base ?? $item->quantity)) }} {{ $item->product?->unit }}</td>
                <td>{{ $item->stockTransaction?->reason ?? '-' }}</td>
                <td>{{ $item->stockTransaction?->createdBy?->name ?? '-' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
