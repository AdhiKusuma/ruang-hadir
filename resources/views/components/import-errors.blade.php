@props(['errors' => []])

<ol class="import-error-list">
    @foreach($errors as $message)
        @php
            $hasRow = preg_match('/^Baris\s+(\d+):\s*(.*)$/su', (string) $message, $parts);
            $detail = $hasRow ? $parts[2] : (string) $message;
            if (str_contains($detail, 'ID kantor dan Nama kantor merujuk ke kantor yang berbeda.')) {
                $detail .= ' ID kantor dari file bisa berbeda dengan ID di server. Periksa baris tersebut, lalu gunakan Kode kantor yang sesuai atau kosongkan ID kantor dan isi Nama kantor yang unik.';
            }
        @endphp
        <li>
            <span class="import-error-location">{{ $hasRow ? 'Baris '.number_format((int) $parts[1], 0, ',', '.') : 'File / proses' }}</span>
            <p>{{ $detail }}</p>
        </li>
    @endforeach
</ol>
