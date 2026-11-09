<table>
    <thead>
        <tr>
            <th>Kode</th>
            <th>Nama Barang</th>
            <th>Kategori</th>
            <th>Satuan</th>
            <th>Stok Saat Ini</th>
            <th>Stok Minimum</th>
            <th>Kondisi</th>
            <th>Harga Beli</th>
            <th>Harga Jual</th>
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
