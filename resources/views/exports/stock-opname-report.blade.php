<table>
    <thead>
        <tr>
            <th>Nomor Opname</th>
            <th>Tanggal</th>
            <th>Status</th>
            <th>Jumlah Item</th>
            <th>Catatan</th>
            <th>Kode Barang</th>
            <th>Nama Barang</th>
            <th>Stok Sistem</th>
            <th>Stok Fisik</th>
            <th>Selisih</th>
            <th>Alasan Selisih</th>
            <th>Dibuat Oleh</th>
            <th>Dikonfirmasi Oleh</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($opnames as $opname)
            @foreach ($opname->items as $item)
                <tr>
                    <td>{{ $opname->opname_number }}</td>
                    <td>{{ $opname->opname_date?->format('Y-m-d') }}</td>
                    <td>{{ $opname->status }}</td>
                    <td>{{ $opname->items_count }}</td>
                    <td>{{ $opname->note ?? '-' }}</td>
                    <td>{{ $item->product?->code }}</td>
                    <td>{{ $item->product?->name }}</td>
                    <td>{{ $item->system_stock }}</td>
                    <td>{{ $item->physical_stock ?? '-' }}</td>
                    <td>{{ $item->difference ?? '-' }}</td>
                    <td>{{ $item->difference_reason ?? '-' }}</td>
                    <td>{{ $opname->createdBy?->name ?? '-' }}</td>
                    <td>{{ $opname->confirmedBy?->name ?? '-' }}</td>
                </tr>
            @endforeach
        @endforeach
    </tbody>
</table>
