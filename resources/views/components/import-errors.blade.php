@props(['errors' => []])

<ol class="import-error-list">
    @foreach($errors as $message)
        @php
            $hasRow = preg_match('/^Baris\s+(\d+):\s*(.*)$/su', (string) $message, $parts);
        @endphp
        <li>
            <span class="import-error-location">{{ $hasRow ? 'Baris '.number_format((int) $parts[1], 0, ',', '.') : 'File / proses' }}</span>
            <p>{{ $hasRow ? $parts[2] : $message }}</p>
        </li>
    @endforeach
</ol>
