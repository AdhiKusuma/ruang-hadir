@props(['from' => '', 'to' => '', 'label' => 'Tanggal', 'fromName' => 'from', 'toName' => 'to', 'clearable' => false, 'completeMessage' => 'Rentang dipilih · klik Terapkan untuk memfilter'])

<div class="report-range" data-report-range data-today="{{ now(config('attendance.timezone'))->toDateString() }}" data-complete-message="{{ $completeMessage }}">
    <span class="report-range-label">{{ $label }}</span>
    <input type="hidden" name="{{ $fromName }}" value="{{ $from }}" data-range-from>
    <input type="hidden" name="{{ $toName }}" value="{{ $to }}" data-range-to>
    <button class="report-range-trigger" type="button" data-range-toggle aria-expanded="false" aria-haspopup="dialog" aria-label="Pilih rentang tanggal">
        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18"/></svg>
        <span data-range-summary>{{ $from && $to ? implode('/', array_reverse(explode('-', $from))).' – '.implode('/', array_reverse(explode('-', $to))) : 'Semua tanggal' }}</span>
    </button>
    <div class="report-range-popover" data-range-popover role="dialog" aria-label="Pilih rentang tanggal" hidden>
        <div class="report-range-heading">
            <button type="button" data-range-prev aria-label="Bulan sebelumnya">‹</button>
            <strong data-range-month></strong>
            <button type="button" data-range-next aria-label="Bulan berikutnya">›</button>
        </div>
        <div class="report-range-weekdays" aria-hidden="true"><span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span></div>
        <div class="report-range-days" data-range-days></div>
        <div class="report-range-footer"><span data-range-hint>Klik tanggal awal, lalu tanggal akhir</span>@if($clearable)<button type="button" data-range-clear>Semua tanggal</button>@endif<button type="button" data-range-close>Selesai</button></div>
    </div>
</div>
