<details class="talenta-report-help">
<summary>Keterangan dan aturan perhitungan</summary>
<div class="talenta-report-notes">
    <p><strong>Perhitungan sampai {{ now(config('attendance.timezone'))->format('d/m/Y') }}.</strong> Hari mendatang kosong dan tidak dihitung sebagai absent. Hari libur tanpa absensi dibiarkan kosong sesuai template.</p>
    <p>Hari Minggu dan hari libur hanya dihitung Hadir untuk Satpam; pegawai lainnya dihitung libur. Satpam mengikuti shift fleksibel. Hari kerja yang sudah lewat tanpa clock in dan clock out dihitung sebagai Absent. Unit kerja atau Level <strong>—</strong> berarti metadata SIMPEG belum tersedia atau belum dapat dipastikan. Filter status memilih pegawai yang memenuhi status tersebut; seluruh tanggal dan total dalam periode tetap ditampilkan sesuai cakupan akses.</p>
    <p>Pemetaan pengajuan: SAKIT → SDS, CUTI → CT, DINAS_LUAR → DLK. Keterangan kode tambahan hanya ditampilkan jika digunakan pada data rekap.</p>
</div>
<details class="talenta-legend"><summary>Keterangan kode kehadiran</summary><p>{{ $talentaReport['legend'] }}</p></details>
</details>
<div class="admin-report-table-wrap talenta-table-wrap" tabindex="0" aria-label="Rekap Breakdown, geser untuk melihat seluruh tanggal dan total">
    <table class="admin-report-table talenta-report-table" style="--talenta-day-count: {{ $talentaReport['dates']->count() }}; --talenta-total-count: {{ count(\App\Services\TalentaAttendanceReport::TOTALS) }}">
        <colgroup>
            @foreach([36, 80, 210, 140, 160, 230, 110, 110] as $width)<col style="width: {{ $width }}px">@endforeach
            @foreach($talentaReport['dates'] as $date)<col style="width: 44px">@endforeach
            @foreach(\App\Services\TalentaAttendanceReport::TOTALS as $column)<col style="width: 84px">@endforeach
        </colgroup>
        <thead>
            <tr>
                @foreach(['No', 'NIP', 'Pegawai', 'Unit kerja', 'Kantor', 'Jabatan', 'Level', 'Status pegawai'] as $column)
                    <th class="talenta-identity" rowspan="2" scope="col">{{ $column }}</th>
                @endforeach
                @foreach($talentaReport['dates']->groupBy(fn ($date) => $date->format('Y-m')) as $dates)
                    <th class="talenta-month-heading" scope="colgroup" colspan="{{ $dates->count() }}">{{ $dates->first()->copy()->locale('id')->translatedFormat('F Y') }}</th>
                @endforeach
                <th class="talenta-month-heading" scope="colgroup" colspan="{{ count(\App\Services\TalentaAttendanceReport::TOTALS) }}">Total (hari)</th>
            </tr>
            <tr>
                @foreach($talentaReport['dates'] as $date)<th @class(['talenta-date-heading', 'is-sunday' => $date->isSunday()]) scope="col" title="{{ $date->copy()->locale('id')->translatedFormat('l, d F Y') }}">{{ $date->day }}</th>@endforeach
                @foreach(\App\Services\TalentaAttendanceReport::TOTALS as $column)<th class="talenta-total-heading" scope="col">{{ $column }}</th>@endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($talentaEmployees as $employee)
                <tr>
                    <td>{{ $talentaEmployees->firstItem() + $loop->index }}</td>
                    @foreach(['employee_id', 'name', 'unit', 'office', 'job', 'level', 'employment_status'] as $column)<td class="talenta-identity" title="{{ $employee[$column] }}">{{ $employee[$column] }}</td>@endforeach
                    @foreach($employee['days'] as $day => $code)
                        <td @class(['talenta-day', 'is-sunday' => $talentaReport['dates'][$loop->index]->isSunday()])><span class="talenta-code" title="{{ $day }}">{{ $code ?: '—' }}</span></td>
                    @endforeach
                    @foreach($employee['totals'] as $total)<td class="talenta-total">{{ $total }}</td>@endforeach
                </tr>
            @empty
                <tr><td colspan="{{ 8 + count(\App\Services\TalentaAttendanceReport::TOTALS) + $talentaReport['dates']->count() }}" class="admin-directory-empty">Tidak ada pegawai sesuai filter dan cakupan admin.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@if($talentaEmployees->hasPages())<div class="admin-report-pagination"><div class="pagination">{{ $talentaEmployees->links() }}</div></div>@endif
