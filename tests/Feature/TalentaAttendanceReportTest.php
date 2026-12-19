<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\User;
use App\Services\AdminReportService;
use App\Services\TalentaAttendanceExport;
use App\Services\TalentaAttendanceReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TalentaAttendanceReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00', 'Asia/Jakarta'));
        config(['database.connections.simpeg.database' => null]);
    }

    private function attendance(User $user, string $day, string $action, string $time): void
    {
        Attendance::create(['employee_id' => $user->employee_id, 'employee_name' => $user->name,
            'attendance_date' => $day, 'logged_at' => $day.' '.$time, 'action' => $action, 'source' => 'browser-geolocation']);
    }

    private function filters(string $from = '2026-12-14', string $to = '2026-12-18'): array
    {
        return ['from' => Carbon::parse($from), 'to' => Carbon::parse($to), 'search' => '', 'office_id' => '', 'branch_office_id' => '', 'office_type' => '', 'status' => ''];
    }

    public function test_daily_codes_and_totals_reconcile_with_working_days_leave_and_holidays(): void
    {
        $user = User::factory()->create();
        Holiday::create(['holiday_date' => '2026-12-16', 'name' => 'Libur uji', 'active' => true]);
        $this->attendance($user, '2026-12-14', 'CHECK_IN', '07:30:00');
        $this->attendance($user, '2026-12-14', 'CHECK_OUT', '15:00:00');
        $this->attendance($user, '2026-12-18', 'CHECK_OUT', '16:00:00');
        AttendanceRequest::create(['request_id' => 'LEAVE-TALENTA', 'employee_id' => $user->employee_id, 'employee_name' => $user->name,
            'submitted_at' => now(), 'attendance_date' => '2026-12-17', 'request_type' => 'CUTI', 'status' => 'APPROVED']);
        $f = $this->filters();
        $report = app(TalentaAttendanceReport::class)->build(app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']), $f);
        $employee = $report['employees']->first();
        $this->assertSame(['2026-12-14' => 'H', '2026-12-15' => 'A', '2026-12-16' => '', '2026-12-17' => 'CT', '2026-12-18' => 'H/NCI'], $employee['days']);
        $this->assertSame([4, 2, 1, 1, 0, 1, 0, 0, 0, 1, 0], $employee['totals']);
        $this->assertSame('—', $employee['level']);
        $this->assertSame('—', $employee['unit']);
        $this->assertSame(TalentaAttendanceReport::LEGEND, $report['legend']);
        $this->assertStringNotContainsString('IPC =', $report['legend']);
        $this->assertStringNotContainsString('CM =', $report['legend']);
    }

    public function test_optional_legend_codes_appear_only_when_used_in_filtered_data_and_export(): void
    {
        foreach (['CM' => 'Cuti menikah', 'IZIN_PRIBADI' => 'Izin pribadi'] as $code => $name) {
            LeaveType::create(['code' => $code, 'name' => $name, 'active' => true]);
            $employee = User::factory()->create();
            AttendanceRequest::create(['request_id' => 'LEGEND-'.$code, 'employee_id' => $employee->employee_id,
                'employee_name' => $employee->name, 'submitted_at' => now(), 'attendance_date' => '2026-12-14',
                'request_type' => $code, 'status' => 'APPROVED']);
        }
        $f = $this->filters('2026-12-14', '2026-12-14');
        $rows = app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']);
        $report = app(TalentaAttendanceReport::class)->build($rows, $f);
        $this->assertStringContainsString('CM = Cuti Menikah', $report['legend']);
        $this->assertStringContainsString('IZN = Izin', $report['legend']);
        $this->assertStringNotContainsString('CKM =', $report['legend']);
        $book = app(TalentaAttendanceExport::class)->build($report, $f);
        try {
            $legend = $book->getActiveSheet()->getCell('A3')->getValue();
            $this->assertStringContainsString('CM = Cuti Menikah', $legend);
            $this->assertStringNotContainsString('IPC =', $legend);
        } finally {
            $book->disconnectWorksheets();
        }
        $filtered = app(TalentaAttendanceReport::class)->build($rows->where('request_type', 'CM'), $f);
        $this->assertStringContainsString('CM = Cuti Menikah', $filtered['legend']);
        $this->assertStringNotContainsString('IZN =', $filtered['legend']);
    }

    public function test_future_and_current_unfinished_days_are_not_marked_absent_and_guards_remain_flexible(): void
    {
        $employee = User::factory()->create();
        $guard = User::factory()->create(['department' => 'Satpam']);
        $this->attendance($guard, '2026-12-18', 'CHECK_IN', '12:00:00');
        $this->attendance($guard, '2026-12-18', 'CHECK_OUT', '14:00:00');
        $f = $this->filters('2026-12-18', '2026-12-20');
        $rows = app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']);
        $report = app(TalentaAttendanceReport::class)->build($rows, $f);
        $regular = $report['employees']->firstWhere('employee_id', $employee->employee_id);
        $flex = $report['employees']->firstWhere('employee_id', $guard->employee_id);
        $this->assertSame('', $regular['days']['2026-12-19']);
        $this->assertSame('', $regular['days']['2026-12-20']);
        $this->assertSame('H', $flex['days']['2026-12-18']);
        $this->assertSame(0, $flex['totals'][3]);
        $this->assertSame(0, $flex['totals'][8]);
    }

    public function test_guard_absence_counts_past_workdays_but_preserves_flexible_hours_leave_and_holidays(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 18:00:00', 'Asia/Jakarta'));
        $guard = User::factory()->create(['role' => 'employee', 'active' => true, 'department' => 'Satpam']);
        Holiday::create(['holiday_date' => '2026-12-15', 'name' => 'Libur uji', 'active' => true]);
        $this->attendance($guard, '2026-12-16', 'CHECK_IN', '12:00:00');
        $this->attendance($guard, '2026-12-16', 'CHECK_OUT', '14:00:00');
        AttendanceRequest::create(['request_id' => 'GUARD-LEAVE', 'employee_id' => $guard->employee_id,
            'employee_name' => $guard->name, 'submitted_at' => now(), 'attendance_date' => '2026-12-17',
            'request_type' => 'CUTI', 'status' => 'APPROVED']);
        $f = $this->filters('2026-12-13', '2026-12-20');

        // Verify both raw attendance and the historical daily-fact path.
        foreach ([false, true] as $withFacts) {
            if ($withFacts) {
                app(\App\Services\AttendanceFactService::class)->refreshRange($f['from'], $f['to']);
            }
            $report = app(TalentaAttendanceReport::class)->build(
                app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']), $f,
            );
            $row = $report['employees']->firstWhere('employee_id', $guard->employee_id);
            $this->assertSame([
                '2026-12-13' => '', '2026-12-14' => 'A', '2026-12-15' => '',
                '2026-12-16' => 'H', '2026-12-17' => 'CT', '2026-12-18' => 'A',
                '2026-12-19' => '', '2026-12-20' => '',
            ], $row['days']);
            $this->assertSame(5, $row['totals'][0]);
            $this->assertSame(2, $row['totals'][2]);
            $this->assertSame(2, $row['totals'][3]);
            $this->assertSame(1, $row['totals'][5]);
            $this->assertSame(0, $row['totals'][8]);
        }
    }

    public function test_breakdown_separates_business_travel_and_omits_early_in_in_table_and_export(): void
    {
        $traveller = User::factory()->create(['name' => 'A Traveller']);
        $early = User::factory()->create(['name' => 'B Early']);
        $late = User::factory()->create(['name' => 'C Late']);
        foreach (['2026-12-14' => 'DINAS_LUAR', '2026-12-15' => 'CUTI', '2026-12-16' => 'SAKIT'] as $day => $type) {
            AttendanceRequest::create(['request_id' => 'BREAKDOWN-'.$type, 'employee_id' => $traveller->employee_id,
                'employee_name' => $traveller->name, 'submitted_at' => now(), 'attendance_date' => $day,
                'request_type' => $type, 'status' => 'APPROVED']);
        }
        $this->attendance($early, '2026-12-14', 'CHECK_IN', '07:00:00');
        $this->attendance($early, '2026-12-14', 'CHECK_OUT', '16:00:00');
        $this->attendance($early, '2026-12-15', 'CHECK_IN', '07:00:00');
        $this->attendance($late, '2026-12-16', 'CHECK_IN', '09:00:00');
        $this->attendance($late, '2026-12-16', 'CHECK_OUT', '16:00:00');
        $f = $this->filters('2026-12-14', '2026-12-16');
        $report = app(TalentaAttendanceReport::class)->build(
            app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']), $f,
        );
        $travelRow = $report['employees']->firstWhere('employee_id', $traveller->employee_id);
        $earlyRow = $report['employees']->firstWhere('employee_id', $early->employee_id);
        $this->assertSame('H/LI', $report['employees']->firstWhere('employee_id', $late->employee_id)['days']['2026-12-16']);
        $this->assertSame(1, $report['employees']->firstWhere('employee_id', $late->employee_id)['totals'][8]);
        $this->assertSame(['2026-12-14' => 'DLK', '2026-12-15' => 'CT', '2026-12-16' => 'SDS'], $travelRow['days']);
        $this->assertSame([3, 0, 0, 0, 1, 1, 0, 1, 0, 0, 0], $travelRow['totals']);
        $this->assertSame(['2026-12-14' => 'H', '2026-12-15' => 'H/NCO', '2026-12-16' => 'A'], $earlyRow['days']);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.attendance', [
            'report_view' => 'talenta', 'from' => '2026-12-14', 'to' => '2026-12-16',
        ]))->assertOk()->assertSee('Dinas luar kota')
            ->assertDontSee('Hadir di luar hari kerja')->assertDontSee('Hari tanpa jadwal')->assertDontSee('Early Clock Out')
            ->assertDontSee('EI =')->assertDontSee('EO =')->assertSee('LI = Terlambat');

        $book = app(TalentaAttendanceExport::class)->build($report, $f);
        try {
            $sheet = $book->getActiveSheet();
            $headers = $sheet->rangeToArray('L5:V5')[0];
            $this->assertSame(TalentaAttendanceReport::TOTALS, $headers);
            $this->assertContains('Terlambat', $headers);
            $this->assertSame(1, $sheet->getCell('T8')->getValue());
            $this->assertSame('Dinas luar kota', $sheet->getCell('S5')->getValue());
            $this->assertSame(1, $sheet->getCell('S6')->getValue());
            $this->assertSame(0, $sheet->getCell('R6')->getValue());
            $this->assertStringNotContainsString('EI =', $sheet->getCell('A3')->getValue());
            $this->assertStringNotContainsString('EO =', $sheet->getCell('A3')->getValue());
            $this->assertStringContainsString('LI = Terlambat', $sheet->getCell('A3')->getValue());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_holiday_attendance_is_counted_only_for_guards_without_deleting_regular_employee_logs(): void
    {
        $regular = User::factory()->create(['name' => 'A Regular', 'department' => 'Staf TI']);
        $guard = User::factory()->create(['name' => 'B Guard', 'department' => 'Satpam']);
        $outOnly = User::factory()->create(['name' => 'C Guard', 'department' => 'Satpam']);
        Holiday::create(['holiday_date' => '2026-12-11', 'name' => 'Libur uji', 'active' => true]);
        foreach ([$regular, $guard] as $employee) {
            $this->attendance($employee, '2026-12-13', 'CHECK_IN', '07:45:00');
            $this->attendance($employee, '2026-12-13', 'CHECK_OUT', '16:00:00');
            $this->attendance($employee, '2026-12-11', 'CHECK_IN', '07:45:00');
            $this->attendance($employee, '2026-12-11', 'CHECK_OUT', '16:00:00');
        }
        $this->attendance($guard, '2026-12-06', 'CHECK_IN', '07:45:00');
        $this->attendance($outOnly, '2026-12-13', 'CHECK_OUT', '16:00:00');
        $f = $this->filters('2026-12-06', '2026-12-13');
        foreach ([false, true] as $withFacts) {
            if ($withFacts) app(\App\Services\AttendanceFactService::class)->refreshRange($f['from'], $f['to']);
            $report = app(TalentaAttendanceReport::class)->build(
                app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']), $f,
            );
            $regularRow = $report['employees']->firstWhere('employee_id', $regular->employee_id);
            $guardRow = $report['employees']->firstWhere('employee_id', $guard->employee_id);
            $this->assertSame('', $regularRow['days']['2026-12-13']);
            $this->assertSame('', $regularRow['days']['2026-12-11']);
            $this->assertSame(0, $regularRow['totals'][1]);
            $this->assertSame(3, $regularRow['totals'][2]);
            $this->assertSame('H', $guardRow['days']['2026-12-13']);
            $this->assertSame('H', $guardRow['days']['2026-12-11']);
            $this->assertSame('', $report['employees']->firstWhere('employee_id', $outOnly->employee_id)['days']['2026-12-11']);
            $this->assertSame('H/NCO', $guardRow['days']['2026-12-06']);
            $this->assertSame('H/NCI', $report['employees']->firstWhere('employee_id', $outOnly->employee_id)['days']['2026-12-13']);
            $this->assertSame(4, Attendance::where('employee_id', $regular->employee_id)->count());
            $book = app(TalentaAttendanceExport::class)->build($report, $f);
            try {
                $sheet = $book->getActiveSheet();
                $this->assertSame('', $sheet->getCell('P6')->getValue());
                $this->assertSame('H', $sheet->getCell('P7')->getValue());
                $this->assertSame('', $sheet->getCell('N6')->getValue());
                $this->assertSame('H', $sheet->getCell('N7')->getValue());
                $this->assertSame(0, $sheet->getCell('R6')->getValue());
            } finally {
                $book->disconnectWorksheets();
            }
        }
    }

    public function test_status_filter_selects_employees_but_preserves_all_dates_and_totals_in_table_and_export(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'active' => true, 'department' => 'AO Kredit']);
        User::factory()->create(['role' => 'employee', 'active' => true, 'department' => 'AO Kredit']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->attendance($employee, '2026-12-12', 'CHECK_IN', '07:30:00');
        $this->attendance($employee, '2026-12-12', 'CHECK_OUT', '13:00:00');
        $this->attendance($employee, '2026-12-16', 'CHECK_IN', '07:30:00');
        $this->attendance($employee, '2026-12-17', 'CHECK_IN', '09:00:00');
        $this->attendance($employee, '2026-12-17', 'CHECK_OUT', '16:00:00');
        AttendanceRequest::create(['request_id' => 'FILTER-PERIOD-LEAVE', 'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name, 'submitted_at' => now(), 'attendance_date' => '2026-12-15',
            'request_type' => 'CUTI', 'status' => 'APPROVED']);
        $totals = [6, 3, 1, 2, 0, 1, 0, 0, 1, 0, 1];
        $query = ['report_view' => 'talenta', 'from' => '2026-12-12', 'to' => '2026-12-18', 'status' => 'present'];
        foreach (['present', 'complete', 'late', 'leave'] as $status) {
            $this->actingAs($admin)->get(route('admin.attendance', array_merge($query, ['status' => $status])))
                ->assertOk()->assertViewHas('talentaEmployees', function ($rows) use ($employee, $totals) {
                    $row = $rows->first();
                    return $rows->total() === 1 && $row['employee_id'] === $employee->employee_id
                        && $row['days']['2026-12-13'] === '' && $row['days']['2026-12-14'] === 'A'
                        && $row['days']['2026-12-15'] === 'CT' && $row['days']['2026-12-16'] === 'H/NCO'
                        && $row['totals'] === $totals;
                });
        }
        $response = $this->get(route('admin.attendance.export', array_merge($query, ['format' => 'talenta'])))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'breakdown-status-').'.xlsx';
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame('', (string) $sheet->getCell('J6')->getValue());
            $this->assertSame('A', $sheet->getCell('K6')->getValue());
            $this->assertSame('CT', $sheet->getCell('L6')->getValue());
            $this->assertSame($totals, $sheet->rangeToArray('P6:Z6', null, true, false)[0]);
            $this->assertSame(6, $sheet->getHighestRow());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
        // Daily history retains its existing per-date filter.
        $this->get(route('admin.attendance', array_merge($query, ['report_view' => 'daily'])))
            ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 3);
    }

    public function test_complete_status_requires_both_clock_in_and_clock_out_even_before_end_of_day(): void
    {
        $employee = User::factory()->create(['department' => 'AO Kredit']);
        $this->attendance($employee, '2026-12-19', 'CHECK_IN', '07:30:00');
        $f = $this->filters('2026-12-19', '2026-12-19');
        $rows = app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']);
        $complete = app(TalentaAttendanceReport::class)->build($rows, array_merge($f, ['status' => 'complete']));
        $present = app(TalentaAttendanceReport::class)->build($rows, array_merge($f, ['status' => 'present']));
        $this->assertCount(0, $complete['employees']);
        $this->assertSame('H', $present['employees']->first()['days']['2026-12-19']);
    }

    public function test_export_round_trip_matches_template_headers_month_groups_and_literal_identifiers(): void
    {
        User::factory()->create(['employee_id' => '001-002', 'name' => '=Literal employee']);
        $f = $this->filters('2026-11-21', '2026-12-20');
        $report = app(TalentaAttendanceReport::class)->build(app(AdminReportService::class)->attendanceReportRows($f['from'], $f['to']), $f);
        $book = app(TalentaAttendanceExport::class)->build($report, $f);
        $path = tempnam(sys_get_temp_dir(), 'talenta-test-').'.xlsx';
        try {
            (new Xlsx($book))->save($path);
            $saved = IOFactory::load($path);
            $sheet = $saved->getActiveSheet();
            $this->assertSame('Rekap Breakdown', $sheet->getTitle());
            $this->assertSame('AW', $sheet->getHighestColumn());
            $this->assertContains('I4:R4', array_values($sheet->getMergeCells()));
            $this->assertContains('S4:AL4', array_values($sheet->getMergeCells()));
            $this->assertSame('D6', $sheet->getFreezePane());
            $this->assertSame('Periode: 21/11/2026 – 20/12/2026', $sheet->getCell('A2')->getValue());
            $this->assertSame('Level', $sheet->getCell('G4')->getValue());
            $this->assertSame('Hari kerja', $sheet->getCell('AM5')->getValue());
            $this->assertSame('No Clock Out', $sheet->getCell('AW5')->getValue());
            $this->assertSame('001-002', $sheet->getCell('B6')->getValue());
            $this->assertSame('s', $sheet->getCell('B6')->getDataType());
            $this->assertSame('=Literal employee', $sheet->getCell('C6')->getValue());
            $this->assertSame('s', $sheet->getCell('C6')->getDataType());
            $this->assertSame(21, $sheet->getCell('I5')->getValue());
            $this->assertSame('A', $sheet->getCell('I6')->getValue());
            $this->assertSame('FEE2E2', $sheet->getStyle('I6')->getFill()->getStartColor()->getRGB());
            $this->assertSame(20, $sheet->getCell('AL5')->getValue());
            $this->assertSame($report['employees']->first()['totals'][0], $sheet->getCell('AM6')->getValue());
            $saved->disconnectWorksheets();
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    public function test_new_tab_and_export_respect_admin_scope_and_existing_filters(): void
    {
        $branch = Office::where('office_code', '002000')->firstOrFail();
        $cash = Office::where('office_code', '002002')->firstOrFail();
        $other = Office::where('office_code', '003000')->firstOrFail();
        $inside = User::factory()->create(['office_id' => $cash->id, 'branch' => $branch->office_name]);
        $outside = User::factory()->create(['office_id' => $other->id, 'branch' => $other->office_name]);
        $admin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $admin->adminOffices()->attach($branch);
        $query = ['report_view' => 'talenta', 'from' => '2026-12-14', 'to' => '2026-12-18', 'office_id' => $cash->id];
        $this->actingAs($admin)->get(route('admin.attendance', $query))->assertOk()
            ->assertViewHas('talentaEmployees', fn ($rows) => $rows->total() === 1 && $rows->first()['employee_id'] === $inside->employee_id)
            ->assertSee('Rekap Breakdown')->assertSee('Ekspor Rekap Breakdown')->assertDontSee($outside->name);
        $response = $this->get(route('admin.attendance.export', array_merge($query, ['format' => 'talenta'])))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'talenta-scope-').'.xlsx';
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $this->assertSame($inside->employee_id, $book->getActiveSheet()->getCell('B6')->getValue());
            $this->assertSame(6, $book->getActiveSheet()->getHighestRow());
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_cutoff_defaults_cover_the_current_twenty_first_to_twentieth_cycle(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.attendance', ['report_view' => 'talenta']))->assertOk()
            ->assertViewHas('filters', fn ($f) => $f['from']->toDateString() === '2026-11-21' && $f['to']->toDateString() === '2026-12-20');
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00', 'Asia/Jakarta'));
        $this->get(route('admin.attendance', ['report_view' => 'talenta']))->assertOk()
            ->assertViewHas('filters', fn ($f) => $f['from']->toDateString() === '2026-12-21' && $f['to']->toDateString() === '2027-01-20');
    }
    public function test_simpeg_metadata_is_read_only_and_maps_matching_position_and_scope(): void
    {
        config(['database.connections.simpeg' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        \Illuminate\Support\Facades\DB::purge('simpeg');
        $db = \Illuminate\Support\Facades\DB::connection('simpeg');
        $db->statement('create table tb_jabatan (id_peg text, status_jab text, tmt_jabatan text, jabatan text, kode_jabatan text, unit_kerja text)');
        $db->statement('create table tb_master_jabatan (kode_jabatan text, nama_jabatan text, nama_unit_kerja text, level text, lingkup text)');
        $office = Office::where('office_code', '002000')->firstOrFail();
        $user = User::factory()->create(['office_id' => $office->id]);
        $db->table('tb_jabatan')->insert(['id_peg' => $user->employee_id, 'status_jab' => 'Aktif', 'tmt_jabatan' => '2026-12-01', 'jabatan' => 'AO Kredit', 'kode_jabatan' => '10', 'unit_kerja' => '002000']);
        $db->table('tb_master_jabatan')->insert(['kode_jabatan' => '10', 'nama_jabatan' => 'AO Kredit', 'nama_unit_kerja' => 'Kantor Cabang', 'level' => 'Staf', 'lingkup' => 'KC']);
        try {
            $metadata = app(\App\Services\TalentaEmployeeMetadata::class)->read(collect([$user]));
            $this->assertEquals(['unit' => 'Kantor Cabang', 'level' => 'Staf', 'job' => 'AO Kredit'], $metadata[$user->employee_id]);
            $this->assertSame(1, $db->table('tb_jabatan')->count());
            $this->assertSame($office->id, $user->fresh()->office_id);
        } finally {
            \Illuminate\Support\Facades\DB::purge('simpeg');
            config(['database.connections.simpeg.database' => null]);
        }
    }

}
