<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Models\FaceProfile;
use App\Models\Holiday;
use App\Models\ImportBatch;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AdminReportService;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use App\Services\OfficeResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AttendanceScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_office_employee_automatically_gets_active_parent_branch(): void
    {
        $cashOffice = Office::query()->where('office_code', '007001')->firstOrFail();
        $parent = Office::query()->where('office_code', $cashOffice->branch_code)->firstOrFail();
        $sibling = Office::query()->where('office_code', '007002')->firstOrFail();
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Kas Suruh',
            'office_id' => null,
        ]);
        $resolver = app(OfficeResolver::class);

        $this->assertEqualsCanonicalizing(
            [$cashOffice->id, $parent->id],
            $resolver->allowedFor($employee)->pluck('id')->all(),
        );
        $this->assertNotContains($sibling->id, $resolver->allowedFor($employee)->pluck('id')->all());

        $employee->update(['office_id' => $cashOffice->id]);
        $this->assertEqualsCanonicalizing(
            [$cashOffice->id, $parent->id],
            $resolver->allowedFor($employee)->pluck('id')->all(),
        );

        $employee->allowedOffices()->sync([$cashOffice->id]);
        $this->assertEqualsCanonicalizing(
            [$cashOffice->id, $parent->id],
            $resolver->allowedFor($employee->fresh())->pluck('id')->all(),
        );
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.employees', ['employee_search' => $employee->employee_id]))
            ->assertOk()
            ->assertViewHas('employeeLocationIds', function ($ids) use ($employee, $cashOffice, $parent): bool {
                $this->assertEqualsCanonicalizing(
                    [$cashOffice->id, $parent->id],
                    $ids[$employee->id]->all(),
                );

                return true;
            });

        $employee->allowedOffices()->detach();
        $parent->update(['active' => false]);
        $this->assertSame([$cashOffice->id], $resolver->allowedFor($employee->fresh())->pluck('id')->all());
    }

    public function test_ambiguous_cash_office_name_does_not_grant_multiple_parent_branches(): void
    {
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Kas Sidoharjo',
            'office_id' => null,
        ]);

        $allowed = app(OfficeResolver::class)->allowedFor($employee);
        $this->assertNotContains(
            Office::query()->where('office_code', '007000')->firstOrFail()->id,
            $allowed->pluck('id')->all(),
        );
        $this->assertNotContains(
            Office::query()->where('office_code', '008000')->firstOrFail()->id,
            $allowed->pluck('id')->all(),
        );
    }

    public function test_exact_cash_office_name_takes_priority_over_similar_names(): void
    {
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Kas Sumber',
            'office_id' => null,
        ]);

        $allowed = app(OfficeResolver::class)->allowedFor($employee);
        $this->assertEqualsCanonicalizing(
            Office::query()->whereIn('office_code', ['002002', '002000'])->pluck('id')->all(),
            $allowed->pluck('id')->all(),
        );
    }

    public function test_legacy_duplicate_office_code_uses_the_coded_parent_mapping(): void
    {
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Kas Karanganyar',
            'office_id' => null,
        ]);

        $allowed = app(OfficeResolver::class)->allowedFor($employee);
        $this->assertEqualsCanonicalizing(
            [
                Office::query()->where('office_code', '010001')->where('branch_code', '010000')->firstOrFail()->id,
                Office::query()->where('office_code', '010000')->firstOrFail()->id,
            ],
            $allowed->pluck('id')->all(),
        );
    }

    public function test_branch_fallback_uses_active_coded_office_and_legacy_name_aliases(): void
    {
        $legacy = Office::create([
            'office_name' => 'Kankas Gondang Rejo',
            'latitude' => -7.4678144,
            'longitude' => 110.8066918,
            'active' => true,
        ]);
        $coded = Office::query()->where('office_code', '010003')->firstOrFail();
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Kas Gondang Rejo',
            'office_id' => null,
        ]);

        $allowed = app(OfficeResolver::class)->allowedFor($employee);
        $this->assertEqualsCanonicalizing(
            [$coded->id, Office::query()->where('office_code', $coded->branch_code)->firstOrFail()->id],
            $allowed->pluck('id')->all(),
        );
        $this->assertNotContains($legacy->id, $allowed->pluck('id')->all());

        $employee->update(['branch' => 'Kantor Cabang Kota Salatiga']);
        $this->assertSame(
            [Office::query()->where('office_code', '006000')->firstOrFail()->id],
            app(OfficeResolver::class)->allowedFor($employee)->pluck('id')->all(),
        );

        Office::query()->where('office_code', '023002')->update(['active' => false]);
        $employee->update(['branch' => 'Kantor Kas Tanjung']);
        $this->assertTrue(app(OfficeResolver::class)->allowedFor($employee)->isEmpty());
    }

    public function test_attendance_office_filter_resolves_legacy_unit_labels_and_office_aliases(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $office = Office::create(['office_name' => 'KC Semarang', 'active' => true]);
        $alias = Office::create(['office_name' => 'Kc. Semarang', 'active' => true]);
        $cashOffice = Office::create(['office_name' => 'KanKas Sidoharjo', 'active' => true]);
        $cashOffice->forceFill(['office_code' => '007002'])->save();
        $otherCashOffice = Office::create(['office_name' => 'KanKas Sidoharjo Wonogiri', 'active' => true]);
        $otherCashOffice->forceFill(['office_code' => '008006'])->save();
        $employee = User::factory()->create([
            'role' => 'employee', 'active' => true,
            'branch' => 'Kantor Cabang Semarang', 'office_id' => null,
        ]);
        $cashEmployee = User::factory()->create([
            'role' => 'employee', 'active' => true,
            'branch' => 'Kantor Kas Sidoharjo', 'office_id' => $cashOffice->id,
        ]);
        $otherCashEmployee = User::factory()->create([
            'role' => 'employee', 'active' => true,
            'branch' => 'Kantor Kas Sidoharjo', 'office_id' => $otherCashOffice->id,
        ]);
        User::factory()->create([
            'role' => 'employee', 'active' => true,
            'branch' => 'Kantor Cabang Tegal', 'office_id' => null,
        ]);

        foreach ([$office, $alias] as $selected) {
            $this->actingAs($admin)->get(route('admin.attendance', [
                'from' => '2026-12-07', 'to' => '2026-12-07',
                'office_id' => $selected->id,
            ]))->assertOk()->assertViewHas('rows', function ($rows) use ($employee, $cashEmployee) {
                return $rows->total() === 2
                    && collect($rows->items())->pluck('user.id')->sort()->values()->all()
                        === collect([$employee->id, $cashEmployee->id])->sort()->values()->all();
            });
            $this->get(route('admin.employees', [
                'date' => '2026-12-07', 'office_id' => $selected->id,
            ]))->assertOk()->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 2
                && collect($rows->items())->pluck('user.id')->sort()->values()->all()
                    === collect([$employee->id, $cashEmployee->id])->sort()->values()->all());
        }
        $this->actingAs($admin)->get(route('admin.attendance', [
            'from' => '2026-12-07', 'to' => '2026-12-07', 'office_id' => $cashOffice->id,
        ]))->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 1
            && $rows->first()['user']->id === $cashEmployee->id);
        foreach ([$cashOffice->id => $cashEmployee, $otherCashOffice->id => $otherCashEmployee] as $officeId => $expected) {
            $this->get(route('admin.employees', [
                'date' => '2026-12-07', 'office_id' => $officeId,
            ]))->assertOk()->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 1
                && $rows->first()['user']->id === $expected->id);
        }
    }

    public function test_admin_login_accepts_employee_id_with_different_casing(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'admin',
            'role' => 'admin',
            'active' => true,
        ]);

        $this->postJson(route('login.identify'), ['employee_id' => 'ADMIN'])
            ->assertOk()
            ->assertJson(['status' => 'recognized', 'role' => 'admin']);

        $this->post(route('login.store'), [
            'employee_id' => 'ADMIN',
            'pin' => 'password',
            'login_type' => 'admin',
        ])->assertRedirectToRoute('login.confirmation');

        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_can_reset_employee_pin_and_employee_can_login(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-RESET',
            'role' => 'admin',
            'active' => true,
        ]);
        $employee = User::factory()->create([
            'employee_id' => '102-157',
            'role' => 'employee',
            'active' => true,
            'name' => 'Adhi Candra Kusuma',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.password', $employee), [
                'pin' => '2468',
                'pin_confirmation' => '2468',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'PIN diperbarui untuk Adhi Candra Kusuma (102-157).');

        $this->postJson(route('login.identify'), ['employee_id' => '102-157'])
            ->assertOk()
            ->assertJson(['status' => 'recognized', 'role' => 'employee']);

        $this->post(route('login.store'), [
            'employee_id' => '102-157',
            'pin' => '2468',
            'login_type' => 'employee',
        ])->assertRedirectToRoute('login.confirmation');

        $this->assertAuthenticatedAs($employee);
    }

    public function test_approved_reimbursement_never_fills_attendance_or_employee_leave_count(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        // Even legacy master data must not classify a reimbursement as leave.
        LeaveType::create(['code' => 'KLAIM', 'name' => 'Klaim lama', 'active' => true]);
        $this->actingAs($employee)->post(route('employee.requests.general'), [
            'request_type' => 'KLAIM', 'start_date' => '2026-12-07',
            'reason' => 'Penggantian pembelian alat tulis Rp150.000',
        ])->assertSessionHasNoErrors();
        $request = AttendanceRequest::where('employee_id', $employee->employee_id)->firstOrFail();
        $this->assertSame('2026-12-07', $request->start_date->toDateString());
        $this->assertSame('2026-12-07', $request->end_date->toDateString());
        $this->assertStringStartsWith('Tanggal transaksi: 07/12/2026', $request->reason);
        $this->actingAs($admin)->post(route('admin.requests.approve', $request))->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $request->fresh()->status);
        $this->assertDatabaseCount('attendances', 0);
        $this->assertDatabaseCount('attendance_daily_facts', 0);
        $rows = app(AdminReportService::class)->attendanceReportRows(Carbon::parse('2026-12-07', config('attendance.timezone')), Carbon::parse('2026-12-08', config('attendance.timezone')));
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('absent', $row['status']);
            $this->assertNull($row['check_in']);
            $this->assertNull($row['check_out']);
        }
        $this->actingAs($employee)->get(route('employee.dashboard', ['date' => '2026-12-08']))->assertOk()->assertViewHas('approvedLeaveCount', 0);
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->id, 'kind' => 'request', 'source_id' => $request->id]);
    }

    public function test_employee_request_history_includes_upcoming_reviewed_requests(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'active' => true]);
        $tomorrow = Carbon::now(config('attendance.timezone'))->addDay()->toDateString();
        $request = AttendanceRequest::create([
            'request_id' => 'REQ-UPCOMING-HISTORY',
            'submitted_at' => now(config('attendance.timezone')),
            'attendance_date' => $tomorrow,
            'start_date' => $tomorrow,
            'end_date' => $tomorrow,
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'request_type' => 'CUTI',
            'reason' => 'Cuti untuk keperluan keluarga',
            'status' => 'APPROVED',
        ]);

        $this->actingAs($employee)
            ->get(route('employee.dashboard'))
            ->assertOk()
            ->assertViewHas('requests', fn ($requests) => $requests->contains('id', $request->id));
    }

    public function test_attendance_excel_export_preserves_filters_and_native_dates_without_face_scores(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee', 'active' => true, 'employee_id' => '001234', 'name' => '=EXPORT TEST']);
        User::factory()->create(['role' => 'employee', 'active' => true, 'name' => 'Pegawai lain']);
        AttendanceRequest::create(['request_id' => 'REQ-EXPORT', 'submitted_at' => now(), 'attendance_date' => '2026-12-06', 'start_date' => '2026-12-06', 'end_date' => '2026-12-10', 'employee_id' => $employee->employee_id, 'employee_name' => $employee->name, 'request_type' => 'DINAS_LUAR', 'status' => 'APPROVED']);
        $response = $this->actingAs($admin)->get(route('admin.attendance.export', ['from' => '2026-12-07', 'to' => '2026-12-08', 'search' => 'EXPORT TEST', 'status' => 'leave']));
        $response->assertOk()->assertDownload('ruang-hadir-laporan-kehadiran-2026-12-07-2026-12-08.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'attendance-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $detail = $book->getSheetByName('Detail harian');
            $summary = $book->getSheetByName('Rekap pegawai');
            $this->assertSame(10, $detail->getHighestDataRow());
            $this->assertSame('001234', $detail->getCell('D9')->getValue());
            $this->assertSame('s', $detail->getCell('E9')->getDataType());
            $this->assertSame('=EXPORT TEST', $detail->getCell('E9')->getValue());
            $this->assertIsNumeric($detail->getCell('B9')->getValue());
            $this->assertSame('dd/mm/yyyy', $detail->getStyle('B9')->getNumberFormat()->getFormatCode());
            $this->assertSame('Dinas luar', $detail->getCell('H9')->getValue());
            $this->assertSame('hh:mm', $detail->getStyle('I9')->getNumberFormat()->getFormatCode());
            $this->assertSame('E9', $detail->getFreezePane());
            $this->assertCount(1, $detail->getTableCollection());
            $this->assertSame(2, $summary->getCell('I9')->getValue());
            $this->assertSame(0, $summary->getCell('H9')->getValue());
            $this->assertNotContains('Skor wajah', $detail->rangeToArray('A8:L8')[0]);
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_attendance_excel_export_omits_non_working_days_by_default(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->create(['role' => 'employee', 'active' => true, 'employee_id' => 'EMP-OFF-EXPORT']);

        $response = $this->actingAs($admin)->get(route('admin.attendance.export', [
            'from' => '2026-12-06',
            'to' => '2026-12-07',
        ]));
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'attendance-off-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $detail = $book->getSheetByName('Detail harian');
            $this->assertSame(9, $detail->getHighestDataRow());
            $this->assertSame('Senin', $detail->getCell('C9')->getValue());
            $this->assertSame(
                'Hadir termasuk terlambat. Hari libur tidak disertakan pada ekspor Semua status.',
                $book->getSheetByName('Rekap pegawai')->getCell('A7')->getValue(),
            );
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_employee_directory_filters_accounts_locations_and_job_data(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $office = Office::create(['office_name' => 'Kantor filter uji', 'branch_name' => 'Cabang filter', 'latitude' => -7, 'longitude' => 110, 'radius_m' => 100, 'active' => true]);
        $employee = User::factory()->create(['role' => 'employee', 'active' => true, 'department' => 'Jabatan filter uji', 'branch' => 'Cabang filter', 'office_id' => $office->id]);
        $inactive = User::factory()->create(['role' => 'employee', 'active' => false, 'department' => 'Jabatan lain', 'branch' => 'Cabang lain']);
        $this->actingAs($admin)->get(route('admin.employees', [
            'branch' => 'Cabang filter', 'department' => 'Jabatan filter uji', 'office_id' => $office->id,
            'location_id' => $office->id, 'active' => '1', 'face' => 'unregistered', 'employee_search' => 'Jabatan filter',
        ]))->assertOk()->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 1 && $rows->first()['user']->id === $employee->id);
        $this->get(route('admin.employees', ['active' => '0']))->assertOk()
            ->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 1 && $rows->first()['user']->id === $inactive->id);
        $this->get(route('admin.employees', ['active' => 'all']))->assertOk()->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 2);
        $this->get(route('admin.employees', ['face' => 'registered']))->assertOk()->assertViewHas('employeeRows', fn ($rows) => $rows->total() === 0);
    }

    public function test_schedule_autosave_returns_json_and_rejects_invalid_active_hours(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $data = ['weekday' => 1, 'label' => 'Senin', 'clock_in' => '08:00', 'clock_out' => '16:30', 'active' => true];
        $this->actingAs($admin)->postJson(route('admin.schedules.store'), $data)->assertOk()->assertJson(['message' => 'Tersimpan']);
        $this->assertTrue(WorkSchedule::where('weekday', 1)->firstOrFail()->active);
        $this->postJson(route('admin.schedules.store'), array_replace($data, ['active' => false]))->assertOk();
        $this->assertFalse(WorkSchedule::where('weekday', 1)->firstOrFail()->active);
        $this->postJson(route('admin.schedules.store'), array_replace($data, ['clock_in' => '']))->assertUnprocessable()->assertJsonValidationErrors('clock_in');
        $this->assertFalse(WorkSchedule::where('weekday', 1)->firstOrFail()->active);
    }

    public function test_dinas_luar_must_stay_in_one_week_and_at_most_five_days(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'active' => true]);

        $this->actingAs($employee)->post(route('employee.requests.general'), [
            'request_type' => 'DINAS_LUAR',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-06',
            'reason' => 'Perjalanan dinas lebih dari batas',
        ])->assertSessionHasErrors('end_date');

        $this->actingAs($employee)->post(route('employee.requests.general'), [
            'request_type' => 'DINAS_LUAR',
            'start_date' => '2026-12-04',
            'end_date' => '2026-12-07',
            'reason' => 'Perjalanan dinas lintas minggu',
        ])->assertSessionHasErrors('end_date');

        $this->assertDatabaseMissing('attendance_requests', [
            'employee_id' => $employee->employee_id,
            'request_type' => 'DINAS_LUAR',
        ]);
    }

    public function test_approved_multi_day_duty_fills_working_day_reports_and_facts_only(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($employee)->post(route('employee.requests.general'), [
            'request_type' => 'DINAS_LUAR', 'start_date' => '2026-12-07',
            'end_date' => '2026-12-11', 'reason' => 'Perjalanan dinas uji',
        ])->assertSessionHasNoErrors();
        $request = AttendanceRequest::where('employee_id', $employee->employee_id)->firstOrFail();
        $this->assertSame('2026-12-11', $request->end_date->toDateString());
        $from = Carbon::parse('2026-12-06', config('attendance.timezone'));
        $to = Carbon::parse('2026-12-12', config('attendance.timezone'));
        $reports = app(AdminReportService::class);
        $this->assertSame('absent', $reports->attendanceReportRows($from, $to)->first(fn ($row) => $row['date']->toDateString() === '2026-12-07')['status']);
        $this->actingAs($admin)->post(route('admin.requests.approve', $request))->assertSessionHasNoErrors();
        $rows = $reports->attendanceReportRows($from, $to);
        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $day) {
            $row = $rows->first(fn ($row) => $row['date']->toDateString() === $day);
            $this->assertSame('leave', $row['status']);
            $this->assertSame('leave', $row['arrival']);
            $this->assertSame(0, $row['late_minutes']);
            $schedule = app(AttendanceService::class)->scheduleFor(Carbon::parse($day));
            $this->assertSame($schedule['start'], $row['check_in']->logged_at->format('H:i'));
            $this->assertSame(config('attendance.timezone'), $row['check_in']->logged_at->timezoneName);
            $this->assertSame($schedule['end'], $row['check_out']->logged_at->format('H:i'));
            $this->assertNull($row['face_score']);
            $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id, 'attendance_date' => $day, 'work_status' => 'LEAVE', 'arrival_status' => 'APPROVED_LEAVE', 'late_minutes' => 0]);
        }
        $this->assertSame('off', $rows->first(fn ($row) => $row['date']->toDateString() === '2026-12-06')['status']);
        $this->assertSame('absent', $rows->first(fn ($row) => $row['date']->toDateString() === '2026-12-12')['status']);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_leave_type_crud_status_and_employee_cache_stay_in_sync(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Cache::put('leave_types:active', collect(), 3600);
        $this->actingAs($admin)->post(route('admin.leave-types.store'), [
            'name' => 'Cuti keluarga uji', 'annual_days' => 3,
        ])->assertSessionHasNoErrors();
        $type = LeaveType::where('name', 'Cuti keluarga uji')->firstOrFail();
        $code = $type->code;
        $this->assertNull(Cache::get('leave_types:active'));
        $this->put(route('admin.leave-types.update', $type), [
            'name' => 'Cuti keluarga', 'annual_days' => 5,
        ])->assertSessionHasNoErrors();
        $this->assertSame($code, $type->fresh()->code);
        $this->patchJson(route('admin.leave-types.status', $type), ['active' => false])
            ->assertOk()->assertJson(['active' => false]);
        $this->assertContains($code, AttendanceRequest::leaveRequestTypes());
        $this->assertFalse($type->fresh()->active);
        $this->delete(route('admin.leave-types.delete', $type))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('leave_types', ['id' => $type->id]);
    }

    public function test_office_display_name_compacts_legacy_branch_prefix_without_changing_stored_value(): void
    {
        $office = new Office(['office_name' => 'Kantor Cabang Rembang']);

        $this->assertSame('KC. Rembang', $office->display_name);
        $this->assertSame('Kantor Cabang Rembang', $office->office_name);
        $this->assertSame('KC. Wonogiri', Office::displayName('Kc. Wonogiri'));
        $this->assertSame('Kantor Pusat', Office::displayName('Kantor Pusat'));
    }

    public function test_admin_pages_render_without_server_errors(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-SMOKE',
            'role' => 'admin',
        ]);

        foreach ([
            'admin.dashboard',
            'admin.employees',
            'admin.assignments',
            'admin.approvals',
            'admin.attendance',
            'admin.audit-logs',
            'admin.users',
            'admin.settings',
            'admin.schedules',
            'admin.leave-types',
            'admin.documents',
            'admin.claims',
            'admin.overtime',
            'admin.offices',
            'admin.imports.create',
        ] as $routeName) {
            $this->actingAs($admin)
                ->get(route($routeName))
                ->assertOk();
        }

        $this->actingAs($admin)->get('/admin/reports')->assertNotFound();
    }

    public function test_authenticated_pages_are_not_browser_cached(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-CACHE',
            'role' => 'admin',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.schedules'))
            ->assertOk()
            ->assertSee('event.persisted', false);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->assertSame('0', $response->headers->get('Expires'));
    }

    public function test_stored_schedule_overrides_fallback_and_disabled_days_are_off(): void
    {
        $date = Carbon::create(2026, 12, 7, 0, 0, 0, config('attendance.timezone'));
        WorkSchedule::query()->where('weekday', 1)->update([
            'clock_in' => '09:00',
            'clock_out' => '17:00',
            'active' => true,
        ]);

        $service = app(AttendanceService::class);
        $this->assertSame('09:00–17:00', $service->scheduleLabelFor($date));

        WorkSchedule::query()->where('weekday', 1)->update(['active' => false]);

        $this->assertSame('Libur', $service->scheduleLabelFor($date));
    }

    public function test_holidays_have_no_schedule_and_active_schedule_requires_both_times(): void
    {
        $date = Carbon::create(2026, 12, 8, 0, 0, 0, config('attendance.timezone'));
        Holiday::query()->create([
            'holiday_date' => $date->toDateString(),
            'name' => 'Hari libur uji',
            'active' => true,
        ]);

        $this->assertNull(app(AttendanceService::class)->scheduleFor($date));

        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-TEST',
            'role' => 'admin',
        ]);
        $response = $this->actingAs($admin)->post(route('admin.schedules.store'), [
            'weekday' => 7,
            'label' => 'Minggu',
            'clock_in' => '',
            'clock_out' => '',
            'active' => '1',
        ]);

        $response->assertSessionHasErrors('clock_in');

        $this->actingAs($admin)
            ->post(route('admin.holidays.store'), [
                'holiday_date' => '2026-12-09',
                'name' => 'Hari libur uji kedua',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('holidays', [
            'holiday_date' => '2026-12-09',
            'name' => 'Hari libur uji kedua',
        ]);
    }

    public function test_employee_and_report_filters_recognize_non_working_days(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-FILTER',
            'role' => 'admin',
        ]);
        User::factory()->create([
            'employee_id' => 'EMP-FILTER',
            'name' => 'Pegawai Filter',
            'role' => 'employee',
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.employees', [
                'date' => '2026-12-06',
                'employee_status' => 'off',
            ]))
            ->assertOk()
            ->assertSeeText('Hari libur');

        $this->actingAs($admin)
            ->get(route('admin.attendance', [
                'from' => '2026-12-06',
                'to' => '2026-12-06',
                'status' => 'off',
            ]))
            ->assertOk()
            ->assertSeeText('Hari libur');
    }

    public function test_admin_settings_update_preserves_work_schedules_and_existing_colors(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-SETTINGS',
            'role' => 'admin',
        ]);
        WorkSchedule::query()->where('weekday', 1)->update([
            'clock_in' => '07:45',
            'clock_out' => '16:00',
            'active' => true,
        ]);
        WorkSchedule::query()->where('weekday', 6)->update([
            'clock_in' => '07:45',
            'clock_out' => '12:00',
            'active' => true,
        ]);
        Setting::updateOrCreate(['key' => 'theme_colors'], ['value' => '["#334455"]']);

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertOk()
            ->assertDontSee('Tema aplikasi web')
            ->assertDontSee('Warna menu admin')
            ->assertDontSee('Latar halaman login')
            ->assertDontSee('Jam masuk default')
            ->assertDontSee('Jam pulang default');

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'geofence_enabled' => '1',
                'face_match_threshold' => '50',
                'token_days' => '60',
                'support_contacts' => [],
            ])
            ->assertRedirect();

        $this->assertSame('07:45', substr((string) WorkSchedule::query()->where('weekday', 1)->value('clock_in'), 0, 5));
        $this->assertSame('16:00', substr((string) WorkSchedule::query()->where('weekday', 1)->value('clock_out'), 0, 5));
        $this->assertSame('12:00', substr((string) WorkSchedule::query()->where('weekday', 6)->value('clock_out'), 0, 5));
        $this->assertSame('["#334455"]', Setting::get('theme_colors'));
    }

    public function test_legacy_attendance_without_status_still_appears_in_late_filter(): void
    {
        $employee = User::factory()->create([
            'employee_id' => 'EMP-LEGACY',
            'name' => 'Pegawai Legacy',
            'role' => 'employee',
            'active' => true,
        ]);
        $date = Carbon::create(2026, 12, 7, 0, 0, 0, config('attendance.timezone'));
        Attendance::query()->create([
            'attendance_date' => $date->toDateString(),
            'logged_at' => $date->copy()->setTime(9, 0),
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'action' => 'CHECK_IN',
            'source' => 'legacy-import',
            'attendance_status' => null,
        ]);

        $rows = app(AdminReportService::class)->attendanceRows($date);

        $this->assertSame('late', $rows->firstWhere('user.employee_id', $employee->employee_id)['arrival']);
    }

    public function test_early_imported_attendance_is_not_late_when_legacy_status_is_stale(): void
    {
        $employee = User::factory()->create([
            'employee_id' => 'EMP-EARLY',
            'name' => 'Pegawai Datang Awal',
            'role' => 'employee',
            'active' => true,
        ]);
        $date = Carbon::create(2026, 12, 5, 0, 0, 0, config('attendance.timezone'));

        Attendance::query()->create([
            'attendance_date' => $date->toDateString(),
            'logged_at' => $date->copy()->setTime(6, 10),
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'action' => 'CHECK_IN',
            'source' => 'legacy-import',
            'attendance_status' => 'LATE',
        ]);

        app(AttendanceFactService::class)->refreshDate($date, true);

        $fact = AttendanceDailyFact::query()
            ->where('employee_id', $employee->employee_id)
            ->where('attendance_date', $date->toDateString())
            ->first();
        $row = app(AdminReportService::class)
            ->attendanceReportRows($date, $date)
            ->firstWhere('user.employee_id', $employee->employee_id);

        $this->assertSame('ON_TIME', $fact?->arrival_status);
        $this->assertSame(0, $fact?->late_minutes);
        $this->assertSame('on_time', $row['arrival']);
        $this->assertSame(0, $row['late_minutes']);
    }

    public function test_only_approved_leave_requests_change_attendance_status_to_leave(): void
    {
        $claimEmployee = User::factory()->create([
            'employee_id' => 'EMP-CLAIM',
            'name' => 'Pegawai Klaim',
            'role' => 'employee',
            'active' => true,
        ]);
        $leaveEmployee = User::factory()->create([
            'employee_id' => 'EMP-CUSTOM-LEAVE',
            'name' => 'Pegawai Cuti Khusus',
            'role' => 'employee',
            'active' => true,
        ]);
        $date = Carbon::create(2026, 12, 7, 0, 0, 0, config('attendance.timezone'));

        LeaveType::query()->create([
            'code' => 'KHUSUS',
            'name' => 'Cuti khusus',
            'annual_days' => null,
            'active' => true,
        ]);
        AttendanceRequest::query()->create([
            'request_id' => 'REQ-CLAIM-001',
            'submitted_at' => $date->copy()->setTime(8, 0),
            'attendance_date' => $date->toDateString(),
            'employee_id' => $claimEmployee->employee_id,
            'employee_name' => $claimEmployee->name,
            'request_type' => 'KLAIM',
            'status' => 'APPROVED',
        ]);
        AttendanceRequest::query()->create([
            'request_id' => 'REQ-CUSTOM-LEAVE-001',
            'submitted_at' => $date->copy()->setTime(8, 1),
            'attendance_date' => $date->toDateString(),
            'employee_id' => $leaveEmployee->employee_id,
            'employee_name' => $leaveEmployee->name,
            'request_type' => 'KHUSUS',
            'status' => 'APPROVED',
        ]);

        $rows = app(AdminReportService::class)->attendanceReportRows($date, $date);

        $this->assertSame('absent', $rows->firstWhere('user.employee_id', $claimEmployee->employee_id)['status']);
        $this->assertSame('leave', $rows->firstWhere('user.employee_id', $leaveEmployee->employee_id)['status']);
    }

    public function test_attendance_report_keeps_newest_dates_before_name_sorting(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-SORT',
            'role' => 'admin',
        ]);
        User::factory()->create([
            'employee_id' => 'EMP-SORT',
            'name' => 'Pegawai Sortir',
            'role' => 'employee',
            'active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.attendance', [
            'from' => '2026-12-03',
            'to' => '2026-12-04',
            'per_page' => 25,
        ]));

        $response->assertOk();
        $this->assertSame('2026-12-04', $response->viewData('rows')->first()['date']->toDateString());
    }

    public function test_attendance_report_renders_lateness_in_hours_and_minutes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee', 'active' => true]);
        Attendance::create([
            'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'attendance_date' => '2026-12-09', 'logged_at' => '2026-12-09 16:00:00',
            'action' => 'CHECK_IN', 'attendance_status' => 'LATE',
        ]);
        $this->actingAs($admin)->get(route('admin.attendance', [
            'from' => '2026-12-09', 'to' => '2026-12-09',
        ]))->assertOk()->assertSee('+8 jam 15 mnt')->assertDontSee('+495 mnt');
    }

    public function test_import_and_export_endpoints_cover_every_advertised_dataset(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-IMPORT',
            'role' => 'admin',
        ]);
        $datasets = [
            'employees', 'offices', 'branch_map', 'attendance', 'geofence_logs',
            'attendance_requests', 'pin_reset_requests', 'admins', 'settings',
        ];

        foreach ($datasets as $dataset) {
            $this->actingAs($admin)
                ->get(route('admin.imports.template', ['dataset' => $dataset]))
                ->assertOk();

            $this->actingAs($admin)
                ->get(route('admin.imports.export', ['dataset' => $dataset]))
                ->assertOk();
        }
    }

    public function test_attendance_request_export_includes_date_range_columns(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-REQUEST-EXPORT',
            'role' => 'admin',
        ]);
        AttendanceRequest::create([
            'request_id' => 'REQ-RANGE-EXPORT',
            'submitted_at' => '2026-12-01 08:00:00',
            'attendance_date' => '2026-12-02',
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-15',
            'employee_id' => 'EMP-RANGE-EXPORT',
            'employee_name' => 'Pegawai Export Rentang',
            'request_type' => 'CUTI',
            'reason' => 'Periode: 02/12/2026 s/d 15/12/2026',
            'status' => 'APPROVED',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.imports.export', ['dataset' => 'attendance_requests']));
        $response->assertOk();
        $lines = preg_split('/\r\n|\r|\n/', trim($response->streamedContent()));
        $header = str_getcsv(ltrim((string) ($lines[0] ?? ''), "\xEF\xBB\xBF"), ';');
        $row = str_getcsv((string) ($lines[1] ?? ''), ';');

        $this->assertContains('Tanggal mulai', $header);
        $this->assertContains('Tanggal selesai', $header);
        $this->assertSame('2026-12-02', $row[3] ?? null);
        $this->assertSame('2026-12-15', $row[4] ?? null);
    }

    public function test_attendance_request_export_date_filter_includes_requests_covering_that_date(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-REQUEST-OVERLAP',
            'role' => 'admin',
        ]);
        AttendanceRequest::create([
            'request_id' => 'REQ-RANGE-OVERLAP',
            'submitted_at' => '2026-12-01 08:00:00',
            'attendance_date' => '2026-12-02',
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-15',
            'employee_id' => 'EMP-RANGE-OVERLAP',
            'employee_name' => 'Pegawai Export Irisan',
            'request_type' => 'CUTI',
            'reason' => 'Cuti beberapa hari',
            'status' => 'APPROVED',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.imports.export', [
            'dataset' => 'attendance_requests',
            'date' => '2026-12-08',
        ]));
        $response->assertOk();
        $lines = preg_split('/\r\n|\r|\n/', trim($response->streamedContent()));

        $this->assertCount(2, $lines);
        $row = str_getcsv((string) ($lines[1] ?? ''), ';');
        $this->assertSame('REQ-RANGE-OVERLAP', $row[0] ?? null);
    }

    public function test_migration_exports_include_both_range_boundaries_and_exclude_other_dates(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['2026-12-02 23:59:59', '2026-12-03 00:00:00', '2026-12-09 23:59:59', '2026-12-10 00:00:00'] as $index => $time) {
            $day = substr($time, 0, 10);
            $employee = 'RANGE-EMP-'.$index;
            Attendance::create(['employee_id' => $employee, 'employee_name' => $employee, 'attendance_date' => $day, 'logged_at' => $time, 'action' => 'CHECK_IN']);
            \App\Models\GeofenceLog::create(['employee_id' => $employee, 'logged_at' => $time, 'expected_action' => 'CHECK_IN', 'status' => 'OUTSIDE_RADIUS']);
            \App\Models\PinResetRequest::create(['request_id' => 'PIN-'.$index, 'employee_id' => $employee, 'employee_name' => $employee, 'created_at_source' => $time]);
            AttendanceRequest::create(['request_id' => 'LEAVE-'.$index, 'employee_id' => $employee, 'employee_name' => $employee, 'submitted_at' => $time, 'attendance_date' => $day, 'request_type' => 'CUTI', 'status' => 'APPROVED']);
        }
        AttendanceRequest::create(['request_id' => 'SPANNING-RANGE', 'employee_id' => 'SPANNING-EMP', 'employee_name' => 'Spanning', 'submitted_at' => '2026-12-01 08:00:00', 'attendance_date' => '2026-12-01', 'start_date' => '2026-12-01', 'end_date' => '2026-12-15', 'request_type' => 'CUTI', 'status' => 'APPROVED']);

        foreach (['attendance', 'geofence_logs', 'attendance_requests', 'pin_reset_requests'] as $dataset) {
            $response = $this->actingAs($admin)->get(route('admin.imports.export', [
                'dataset' => $dataset, 'from' => '2026-12-03', 'to' => '2026-12-09',
            ]))->assertOk();
            $csv = $response->streamedContent();
            $this->assertStringContainsString('RANGE-EMP-1', $csv);
            $this->assertStringContainsString('RANGE-EMP-2', $csv);
            $this->assertStringNotContainsString('RANGE-EMP-0', $csv);
            $this->assertStringNotContainsString('RANGE-EMP-3', $csv);
            if ($dataset === 'attendance_requests') $this->assertStringContainsString('SPANNING-RANGE', $csv);
        }
    }

    public function test_export_rejects_reversed_incomplete_and_invalid_date_ranges(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([['from' => '2026-12-09', 'to' => '2026-12-03'], ['from' => '2026-12-03'], ['to' => '2026-12-09'], ['from' => 'invalid', 'to' => '2026-12-09']] as $range) {
            $this->actingAs($admin)->getJson(route('admin.imports.export', ['dataset' => 'attendance'] + $range))
                ->assertUnprocessable();
        }
        $this->get(route('admin.imports.create'))->assertOk()
            ->assertSee('Import &amp; Export Data', false)
            ->assertSee('data-range-clear', false);
    }

    public function test_exported_requests_can_be_reimported_with_portable_reviewer_and_full_period(): void
    {
        $sourceAdmin = User::factory()->create(['employee_id' => 'PORTABLE-ADMIN', 'role' => 'admin']);
        $employee = User::factory()->create(['employee_id' => 'PORTABLE-EMP', 'role' => 'employee', 'active' => true]);
        AttendanceRequest::create([
            'request_id' => 'PORTABLE-LEAVE', 'submitted_at' => '2026-12-01 08:00:00',
            'attendance_date' => '2026-12-02', 'start_date' => '2026-12-02', 'end_date' => '2026-12-15',
            'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'request_type' => 'CUTI', 'status' => 'APPROVED', 'reviewed_by' => $sourceAdmin->id,
            'reason' => "Cuti; alasan \"keluarga\"\nBaris kedua", 'reviewed_at' => '2026-12-01 09:00:00',
        ]);
        AttendanceRequest::create([
            'request_id' => 'PORTABLE-PENDING', 'submitted_at' => '2026-12-08 08:00:00',
            'attendance_date' => '2026-12-08', 'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name, 'request_type' => 'ATTENDANCE_ERROR',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:40', 'status' => 'PENDING',
        ]);
        $csv = $this->actingAs($sourceAdmin)->get(route('admin.imports.export', ['dataset' => 'attendance_requests']))->streamedContent();
        AttendanceRequest::query()->delete();
        $sourceAdmin->update(['employee_id' => 'PREVIOUS-ADMIN']);
        $targetAdmin = User::factory()->create(['employee_id' => 'PORTABLE-ADMIN', 'role' => 'admin']);

        foreach ([1, 2] as $attempt) {
            $this->actingAs($targetAdmin)->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('exported-requests.csv', $csv),
            ])->assertRedirect()->assertSessionHas('import_batch', fn ($batch) => $batch->rows_read === 2 && $batch->error_count === 0)
                ->assertSessionHas('_old_input.dataset', 'attendance_requests');
        }
        $this->assertDatabaseCount('attendance_requests', 2);
        $this->assertDatabaseHas('attendance_requests', ['request_id' => 'PORTABLE-LEAVE', 'end_date' => '2026-12-15', 'reviewed_by' => $targetAdmin->id, 'status' => 'APPROVED']);
        $this->assertDatabaseHas('attendance_requests', ['request_id' => 'PORTABLE-PENDING', 'status' => 'PENDING']);
        $this->assertDatabaseMissing('attendances', ['employee_id' => $employee->employee_id, 'source' => 'attendance-error-approved']);
    }

    public function test_import_rejects_wrong_dataset_with_specific_guidance_and_visible_error_details(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $csv = "request_id;submitted_at;attendance_date;employee_id;employee_name;request_type;status\nREQ-WRONG;2026-12-08 08:00:00;2026-12-08;EMP-WRONG;Pegawai;CUTI;PENDING";
        $this->actingAs($admin)->from(route('admin.imports.create'))->post(route('admin.imports.store'), [
            'dataset' => 'attendance', 'file' => UploadedFile::fake()->createWithContent('requests.csv', $csv),
        ])->assertRedirect()->assertSessionHas('import_batch', fn ($batch) => $batch->rows_read === 0
            && $batch->error_count === 1 && str_contains($batch->errors[0], 'Pilih "Pengajuan pegawai"'));
        $this->get(route('admin.imports.create'))->assertOk()
            ->assertSee('Jenis data tidak sesuai.')
            ->assertSee('Pengajuan pegawai')
            ->assertSee('Lihat rincian')
            ->assertSee('import-batch-row')
            ->assertDontSee('admin-import-history-detail');
        $this->assertDatabaseCount('attendances', 0);
        $this->assertDatabaseCount('attendance_requests', 0);
    }

    public function test_attendance_csv_import_processes_rows_in_chunks(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-CHUNKED-IMPORT',
            'role' => 'admin',
        ]);
        $lines = ['attendance_date;logged_at;employee_id;employee_name;action'];
        for ($index = 1; $index <= 501; $index++) {
            $time = Carbon::parse('2026-12-08 07:00:00', config('attendance.timezone'))->addSeconds($index)->format('Y-m-d H:i:s');
            $lines[] = '2026-12-08;'.$time.';IMP-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT).';Pegawai '.$index.';CHECK_IN';
        }

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-chunked.csv', implode("\n", $lines)),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', function ($batch): bool {
                return $batch->rows_read === 501
                    && $batch->rows_inserted === 501
                    && $batch->error_count === 0;
            });

        $this->assertDatabaseCount('attendances', 501);
    }

    public function test_imported_approved_leave_preserves_and_refreshes_its_full_date_range(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-REQUEST-IMPORT',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-REQUEST-RANGE',
            'name' => 'Pegawai Import Rentang',
            'role' => 'employee',
            'active' => true,
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;start_date;end_date;employee_id;employee_name;request_type;reason;status',
            'REQ-IMPORT-RANGE;2026-12-01 08:00:00;2026-12-02;2026-12-02;2026-12-05;'.$employee->employee_id.';'.$employee->name.';CUTI;Cuti beberapa hari;APPROVED',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-range.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->error_count === 0 && $batch->rows_inserted === 1);

        $request = AttendanceRequest::where('request_id', 'REQ-IMPORT-RANGE')->firstOrFail();
        $this->assertSame('2026-12-02', $request->start_date->toDateString());
        $this->assertSame('2026-12-05', $request->end_date->toDateString());
        $this->assertSame(4, AttendanceDailyFact::where('employee_id', $employee->employee_id)->where('work_status', 'LEAVE')->count());
        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-04',
            'employee_id' => $employee->employee_id,
            'work_status' => 'LEAVE',
            'request_type' => 'CUTI',
        ]);
    }

    public function test_imported_dinas_luar_rejects_a_period_over_five_days_or_across_weeks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-DINAS-LUAR-RULE',
            'name' => 'Pegawai Import Dinas Luar',
            'role' => 'employee',
            'active' => true,
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;start_date;end_date;employee_id;employee_name;request_type;status;reason',
            'REQ-IMPORT-DINAS-LUAR-RULE;2026-12-01 08:00:00;2026-12-01;2026-12-01;2026-12-06;'.$employee->employee_id.';'.$employee->name.';DINAS_LUAR;APPROVED;Perjalanan dinas',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-dinas-luar-rule.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->rows_read === 1
                && $batch->rows_inserted === 0
                && $batch->error_count === 1
                && str_contains(implode(' ', $batch->errors ?? []), 'maksimal 5 hari'));

        $this->assertDatabaseMissing('attendance_requests', [
            'request_id' => 'REQ-IMPORT-DINAS-LUAR-RULE',
        ]);
    }

    public function test_legacy_imported_leave_can_recover_a_valid_period_from_reason(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-LEGACY-REQUEST-IMPORT',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-LEGACY-RANGE',
            'name' => 'Pegawai Import Lama',
            'role' => 'employee',
            'active' => true,
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;employee_id;employee_name;request_type;reason;status',
            'REQ-IMPORT-LEGACY;2026-12-01 08:00:00;2026-12-02;'.$employee->employee_id.';'.$employee->name.';CUTI;Periode: 02/12/2026 s/d 05/12/2026\\n\\nCuti lama;APPROVED',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-legacy-range.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request = AttendanceRequest::where('request_id', 'REQ-IMPORT-LEGACY')->firstOrFail();
        $this->assertSame('2026-12-02', $request->start_date->toDateString());
        $this->assertSame('2026-12-05', $request->end_date->toDateString());
        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-04',
            'employee_id' => $employee->employee_id,
            'work_status' => 'LEAVE',
        ]);
    }

    public function test_imported_approved_correction_executes_its_attendance_effect(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-CORRECTION',
            'name' => 'Pegawai Koreksi Import',
            'role' => 'employee',
            'active' => true,
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;employee_id;employee_name;request_type;correction_action;correction_time_in;status;reason',
            'REQ-IMPORT-CORRECTION;2026-12-08 08:00:00;2026-12-08;'.$employee->employee_id.';'.$employee->name.';ATTENDANCE_ERROR;CHECK_IN;07:40;APPROVED;Koreksi lupa clock in',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-correction.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->error_count === 0 && $batch->rows_inserted === 1);

        $this->assertDatabaseHas('attendances', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'action' => 'CHECK_IN',
            'source' => 'attendance-error-approved',
            'logged_at' => '2026-12-08 07:40:00',
        ]);
        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'arrival_status' => 'CORRECTION',
        ]);
    }

    public function test_imported_approved_overnight_executes_clock_out_on_period_end(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-OVERNIGHT',
            'name' => 'Pegawai Overnight Import',
            'role' => 'employee',
            'active' => true,
        ]);
        Attendance::create([
            'attendance_date' => '2026-12-07',
            'logged_at' => Carbon::parse('2026-12-07 07:40', config('attendance.timezone')),
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'action' => 'CHECK_IN',
            'source' => 'imported-excel',
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;start_date;end_date;employee_id;employee_name;request_type;status;reason',
            'REQ-IMPORT-OVERNIGHT;2026-12-07 18:00:00;2026-12-07;2026-12-07;2026-12-08;'.$employee->employee_id.';'.$employee->name.';OVERNIGHT;APPROVED;Dinas lintas hari',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-overnight.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendances', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'action' => 'CHECK_OUT',
            'source' => 'overnight-approved',
        ]);
        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'check_out_at' => '2026-12-08 16:00:00',
        ]);
    }

    public function test_imported_claim_and_overtime_do_not_turn_attendance_into_leave(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-NONLEAVE',
            'name' => 'Pegawai Klaim Lembur Import',
            'role' => 'employee',
            'active' => true,
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;employee_id;employee_name;request_type;status;reason',
            'REQ-IMPORT-CLAIM;2026-12-08 08:00:00;2026-12-08;'.$employee->employee_id.';'.$employee->name.';KLAIM;APPROVED;Biaya perjalanan',
            'REQ-IMPORT-OVERTIME;2026-12-08 08:01:00;2026-12-08;'.$employee->employee_id.';'.$employee->name.';LEMBUR;APPROVED;Lembur',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-nonleave.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->error_count === 0 && $batch->rows_inserted === 2);

        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'work_status' => 'ABSENT',
        ]);
        $this->assertDatabaseMissing('attendance_daily_facts', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'work_status' => 'LEAVE',
        ]);
    }

    public function test_stale_pending_import_cannot_roll_back_an_approved_request_range(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-STALE',
            'name' => 'Pegawai Import Stale',
            'role' => 'employee',
            'active' => true,
        ]);
        AttendanceRequest::create([
            'request_id' => 'REQ-IMPORT-STALE',
            'submitted_at' => '2026-12-01 08:00:00',
            'attendance_date' => '2026-12-02',
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-05',
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'request_type' => 'CUTI',
            'status' => 'APPROVED',
        ]);
        $csv = implode("\n", [
            'request_id;submitted_at;attendance_date;start_date;end_date;employee_id;employee_name;request_type;status',
            'REQ-IMPORT-STALE;2026-12-01 08:00:00;2026-12-02;2026-12-02;2026-12-02;'.$employee->employee_id.';'.$employee->name.';CUTI;PENDING',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance_requests',
                'file' => UploadedFile::fake()->createWithContent('requests-stale.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $request = AttendanceRequest::where('request_id', 'REQ-IMPORT-STALE')->firstOrFail();
        $this->assertSame('APPROVED', $request->status);
        $this->assertSame('2026-12-05', $request->end_date->toDateString());
        $this->assertSame(4, AttendanceDailyFact::where('employee_id', $employee->employee_id)->where('work_status', 'LEAVE')->count());
    }

    public function test_branch_map_updates_existing_employee_without_creating_or_reactivating_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-IMPORT-BRANCH',
            'name' => 'Nama Lama',
            'branch' => 'Cabang Lama',
            'active' => false,
            'role' => 'employee',
        ]);
        $password = $employee->password;
        $csv = implode("\n", [
            'employee_id;name;branch',
            'EMP-IMPORT-BRANCH;Nama Baru;Kc. Pati',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'branch_map',
                'file' => UploadedFile::fake()->createWithContent('branch-map.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $employee->refresh();
        $this->assertSame('Nama Baru', $employee->name);
        $this->assertSame('Kc. Pati', $employee->branch);
        $this->assertFalse((bool) $employee->active);
        $this->assertSame($password, $employee->password);
        $this->assertSame(1, User::where('employee_id', 'EMP-IMPORT-BRANCH')->count());
    }

    public function test_attendance_import_resolves_office_by_stable_code_when_source_id_differs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $office = Office::create([
            'office_code' => 'TEST-003000',
            'office_name' => 'Kc. Pati',
            'office_type' => 'Kantor Cabang',
            'latitude' => -6.753003,
            'longitude' => 111.039604,
            'radius_m' => 100,
            'active' => true,
        ]);
        $csv = implode("\n", [
            'attendance_date;logged_at;employee_id;employee_name;action;office_id;office_code;office_name',
            '2026-12-08;2026-12-08 07:40:00;EMP-OFFICE-CODE;Pegawai Office Code;CHECK_IN;999999;TEST-003000;Kc. Pati',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-office-code.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendances', [
            'employee_id' => 'EMP-OFFICE-CODE',
            'office_id' => $office->id,
        ]);
    }

    public function test_attendance_import_resolves_legacy_office_by_name_when_source_id_differs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherOffice = Office::create(['office_name' => 'Kantor Lain', 'active' => true]);
        Office::create(['office_name' => 'Kantor Cabang Utama', 'active' => true]);
        $codedOffice = Office::query()->where('office_code', '001000')->firstOrFail();
        $csv = implode("\n", [
            'attendance_date;logged_at;employee_id;employee_name;action;office_id;office_name',
            '2026-12-16;2026-12-16 07:40:00;EMP-LEGACY-OFFICE;Pegawai Lama;CHECK_IN;'.$otherOffice->id.';Kantor Cabang Utama',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-legacy-office.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->rows_inserted === 1 && $batch->error_count === 0);

        $this->assertDatabaseHas('attendances', [
            'employee_id' => 'EMP-LEGACY-OFFICE',
            'office_id' => $codedOffice->id,
        ]);
    }

    public function test_attendance_import_rejects_ambiguous_legacy_office_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Office::create(['office_name' => 'Kantor Uji Ganda', 'active' => true]);
        Office::create(['office_name' => 'Kantor Uji Ganda', 'active' => true]);
        $csv = implode("\n", [
            'attendance_date;logged_at;employee_id;employee_name;action;office_name',
            '2026-12-16;2026-12-16 07:40:00;EMP-AMBIGUOUS-OFFICE;Pegawai;CHECK_IN;Kantor Uji Ganda',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-ambiguous-office.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->rows_inserted === 0 && $batch->error_count === 1);

        $this->assertDatabaseMissing('attendances', ['employee_id' => 'EMP-AMBIGUOUS-OFFICE']);
    }

    public function test_attendance_import_error_identifies_employee_and_conflicting_office_values(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Office::create(['office_code' => 'TEST-ERROR-01', 'office_name' => 'Kantor Benar', 'active' => true]);
        $csv = implode("\n", [
            'attendance_date;logged_at;employee_id;employee_name;action;office_code;office_name',
            '2026-12-16;2026-12-16 07:40:00;121-059;Pegawai Contoh;CHECK_IN;TEST-ERROR-01;Kantor Salah',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-conflicting-office.csv', $csv),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', fn ($batch): bool => $batch->error_count === 1
                && str_contains($batch->errors[0], 'Baris 2: ID pegawai 121-059')
                && str_contains($batch->errors[0], 'Kantor Benar')
                && str_contains($batch->errors[0], 'Kantor Salah'));

        $this->get(route('admin.imports.create'))
            ->assertOk()
            ->assertSee('ID pegawai 121-059')
            ->assertSee('Kantor Benar')
            ->assertSee('Kantor Salah');
    }

    public function test_import_history_explains_legacy_office_id_conflict(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        ImportBatch::create([
            'filename' => 'attendance.csv',
            'dataset' => 'attendance',
            'imported_by' => $admin->id,
            'rows_read' => 1,
            'error_count' => 1,
            'errors' => ['Baris 594: ID kantor dan Nama kantor merujuk ke kantor yang berbeda.'],
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('admin.imports.create'))
            ->assertOk()
            ->assertSee('Baris 594')
            ->assertSee('ID kantor dari file bisa berbeda dengan ID di server.');
    }

    public function test_attendance_xlsx_import_processes_rows_in_chunks(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-XLSX-IMPORT',
            'role' => 'admin',
        ]);
        $rows = [['attendance_date', 'logged_at', 'employee_id', 'employee_name', 'action']];
        for ($index = 1; $index <= 501; $index++) {
            $rows[] = ['2026-12-08', '2026-12-08 07:'.str_pad((string) intdiv($index, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($index % 60), 2, '0', STR_PAD_LEFT), 'XLSX-'.str_pad((string) $index, 4, '0', STR_PAD_LEFT), 'Pegawai XLSX '.$index, 'CHECK_IN'];
        }
        $workbook = new Spreadsheet;
        $workbook->getActiveSheet()->fromArray($rows, null, 'A1');
        ob_start();
        (new Xlsx($workbook))->save('php://output');
        $content = ob_get_clean();
        $workbook->disconnectWorksheets();
        unset($workbook);

        $this->actingAs($admin)
            ->post(route('admin.imports.store'), [
                'dataset' => 'attendance',
                'file' => UploadedFile::fake()->createWithContent('attendance-chunked.xlsx', $content),
            ])
            ->assertRedirect()
            ->assertSessionHas('import_batch', function ($batch): bool {
                return $batch->rows_read === 501
                    && $batch->rows_inserted === 501
                    && $batch->error_count === 0;
            });

        $this->assertDatabaseCount('attendances', 501);
    }

    public function test_admin_rejection_requires_a_reason_and_records_it(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-REJECT',
            'role' => 'admin',
        ]);
        $request = AttendanceRequest::query()->create([
            'request_id' => 'REQ-REJECT-001',
            'submitted_at' => Carbon::parse('2026-12-04 08:00', config('attendance.timezone')),
            'attendance_date' => '2026-12-04',
            'employee_id' => 'EMP-REJECT',
            'employee_name' => 'Pegawai Pengajuan',
            'request_type' => 'SAKIT',
            'reason' => 'Pemeriksaan kesehatan',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.requests.reject', $request), [])
            ->assertSessionHasErrors('admin_note');

        $this->actingAs($admin)
            ->post(route('admin.requests.reject', $request), ['admin_note' => 'Lampiran belum sesuai.'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('attendance_requests', [
            'id' => $request->id,
            'status' => 'REJECTED',
            'admin_note' => 'Lampiran belum sesuai.',
            'reviewed_by' => $admin->id,
        ]);
    }

    public function test_admin_can_approve_all_pending_requests_matching_filters(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-BULK-APPROVE',
            'role' => 'admin',
        ]);
        $matching = AttendanceRequest::query()->create([
            'request_id' => 'REQ-BULK-001',
            'submitted_at' => Carbon::parse('2026-12-04 08:00', config('attendance.timezone')),
            'attendance_date' => '2026-12-04',
            'employee_id' => 'EMP-BULK-A',
            'employee_name' => 'Pegawai Bulk A',
            'request_type' => 'SAKIT',
            'reason' => 'Pemeriksaan kesehatan',
            'status' => 'PENDING',
        ]);
        $notMatching = AttendanceRequest::query()->create([
            'request_id' => 'REQ-BULK-002',
            'submitted_at' => Carbon::parse('2026-12-04 08:01', config('attendance.timezone')),
            'attendance_date' => '2026-12-04',
            'employee_id' => 'EMP-BULK-B',
            'employee_name' => 'Pegawai Bulk B',
            'request_type' => 'SAKIT',
            'reason' => 'Pemeriksaan kesehatan',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.requests.approve-all'), ['approval_search' => 'Pegawai Bulk A'])
            ->assertRedirect()
            ->assertSessionHas('success', '1 pengajuan berhasil disetujui.');

        $this->assertDatabaseHas('attendance_requests', ['id' => $matching->id, 'status' => 'APPROVED', 'reviewed_by' => $admin->id]);
        $this->assertDatabaseHas('attendance_requests', ['id' => $notMatching->id, 'status' => 'PENDING']);
    }

    public function test_approved_overnight_request_closes_open_clock_out_on_period_end(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-OVERNIGHT',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-OVERNIGHT',
            'name' => 'Pegawai Lintas Hari',
            'role' => 'employee',
            'active' => true,
        ]);

        Attendance::create([
            'attendance_date' => '2026-12-07',
            'logged_at' => Carbon::parse('2026-12-07 07:40', config('attendance.timezone')),
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'action' => 'CHECK_IN',
            'source' => 'browser-geolocation',
            'attendance_status' => 'ON_TIME',
        ]);
        $request = AttendanceRequest::create([
            'request_id' => 'REQ-OVERNIGHT-001',
            'submitted_at' => Carbon::parse('2026-12-07 18:00', config('attendance.timezone')),
            'attendance_date' => '2026-12-07',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name,
            'request_type' => 'OVERNIGHT',
            'reason' => 'Dinas lintas hari',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.requests.approve', $request))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_requests', [
            'id' => $request->id,
            'status' => 'APPROVED',
        ]);
        $this->assertDatabaseHas('attendances', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'action' => 'CHECK_OUT',
            'source' => 'overnight-approved',
        ]);
        $this->assertSame(
            '2026-12-08 16:00:00',
            Attendance::query()
                ->where('employee_id', $employee->employee_id)
                ->where('action', 'CHECK_OUT')
                ->firstOrFail()
                ->logged_at
                ->format('Y-m-d H:i:s'),
        );
        $this->assertDatabaseHas('attendance_daily_facts', [
            'attendance_date' => '2026-12-08',
            'employee_id' => $employee->employee_id,
            'check_out_at' => '2026-12-08 16:00:00',
        ]);
    }

    public function test_admin_can_download_a_private_request_attachment(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-ATTACHMENT',
            'role' => 'admin',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put('attendance-requests/REQ-DOWNLOAD.pdf', 'test attachment');
        $request = AttendanceRequest::query()->create([
            'request_id' => 'REQ-DOWNLOAD',
            'submitted_at' => Carbon::parse('2026-12-04 08:00', config('attendance.timezone')),
            'attendance_date' => '2026-12-04',
            'employee_id' => 'EMP-DOWNLOAD',
            'employee_name' => 'Pegawai Lampiran',
            'request_type' => 'KLAIM',
            'attachment_path' => 'attendance-requests/REQ-DOWNLOAD.pdf',
            'status' => 'PENDING',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.requests.attachment', $request))
            ->assertOk()
            ->assertDownload('lampiran-REQ-DOWNLOAD.pdf');

        Storage::disk('local')->put('attendance-requests/REQ-DOWNLOAD.pdf', "%PDF-1.4\n% preview test\n");
        $preview = $this->get(route('admin.requests.attachment', [$request, 'preview' => 1]));
        $preview->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($employee)->get(route('admin.requests.attachment', [$request, 'preview' => 1]))->assertForbidden();
    }

    public function test_admin_can_assign_an_employee_to_an_office_and_update_department(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-ASSIGN',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-ASSIGN',
            'role' => 'employee',
            'department' => 'Unit lama',
            'branch' => 'Cabang lama',
        ]);
        $office = Office::query()->create([
            'branch_code' => 'CBG-01',
            'branch_name' => 'Cabang Uji',
            'office_type' => 'Cabang',
            'office_name' => 'Kantor Uji',
            'latitude' => -6.9752,
            'longitude' => 110.4155,
            'radius_m' => 100,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.assignments.office'), [
                'employee_id' => $employee->employee_id,
                'office_id' => $office->id,
                'department' => 'AO Kredit',
            ])
            ->assertRedirect(route('admin.assignments'));

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'office_id' => $office->id,
            'department' => 'AO Kredit',
            'branch' => 'Cabang Uji',
        ]);
    }

    public function test_admin_can_allow_multiple_attendance_locations_for_an_employee(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-MULTI-OFFICE',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-MULTI-OFFICE',
            'role' => 'employee',
            'branch' => 'Cabang lama',
        ]);
        $offices = collect(['Kantor Satu', 'Kantor Dua'])->map(fn (string $name, int $index) => Office::query()->create([
            'branch_code' => 'MULTI-'.$index,
            'branch_name' => 'Cabang Uji',
            'office_type' => 'Cabang',
            'office_name' => $name,
            'latitude' => -6.9752 + ($index / 1000),
            'longitude' => 110.4155 + ($index / 1000),
            'radius_m' => 100,
            'active' => true,
        ]));

        $this->actingAs($admin)
            ->post(route('admin.assignments.office'), [
                'employee_id' => $employee->employee_id,
                'office_ids' => $offices->pluck('id')->all(),
                'primary_office_id' => $offices->first()->id,
                'department' => 'AO Kredit',
            ])
            ->assertRedirect(route('admin.assignments'));

        $this->assertDatabaseCount('employee_office_accesses', 2);
        $this->assertSame($offices->pluck('id')->sort()->values()->all(), app(OfficeResolver::class)->allowedFor($employee->fresh())->pluck('id')->sort()->values()->all());

        $directoryUrl = route('admin.employees', ['employee_search' => $employee->employee_id]);
        $this->actingAs($admin)->from($directoryUrl)
            ->post(route('admin.employees.assign-office'), [
                'employee_id' => $employee->employee_id,
                'office_ids' => [$offices->last()->id],
            ])
            ->assertRedirect($directoryUrl)
            ->assertSessionHas('success');
        $this->assertSame([$offices->last()->id], app(OfficeResolver::class)->allowedFor($employee->fresh())->pluck('id')->all());
    }

    public function test_directory_checks_effective_branch_locations_and_employee_overrides(): void
    {
        Office::query()->update(['active' => false]);
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee', 'active' => true, 'branch' => 'Kantor Pusat']);
        $central = Office::create(['office_code' => 'TEST-CENTRAL', 'office_name' => 'Kantor Pusat', 'branch_code' => 'PUSAT', 'active' => true, 'latitude' => -6.9, 'longitude' => 110.4]);
        $second = Office::create(['office_code' => 'TEST-UTAMA', 'office_name' => 'Kc. Utama', 'branch_code' => 'PUSAT', 'branch_name' => 'Kantor Pusat', 'active' => true, 'latitude' => -6.91, 'longitude' => 110.41]);
        $other = Office::create(['office_name' => 'Kantor Tegal', 'active' => true, 'latitude' => -6.92, 'longitude' => 110.42]);

        $this->actingAs($admin)->get(route('admin.employees'))
            ->assertOk()->assertViewHas('employeeLocationIds', function ($ids) use ($employee, $central, $second) {
                $this->assertEqualsCanonicalizing([$central->id, $second->id], $ids[$employee->id]->all());

                return true;
            });
        $employee->allowedOffices()->sync([$other->id]);
        $this->actingAs($admin)->get(route('admin.employees'))
            ->assertOk()->assertViewHas('employeeLocationIds', fn ($ids) => $ids[$employee->id]->all() === [$other->id]);
    }

    public function test_employee_directory_exposes_face_tracking_action(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-FACE-DIRECTORY',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-FACE-DIRECTORY',
            'role' => 'employee',
            'name' => 'Pegawai Face Directory',
        ]);
        FaceProfile::create([
            'user_id' => $employee->id,
            'embedding' => [0.1, 0.2, 0.3],
            'model_version' => 'test-v1',
            'consent_at' => now(),
            'enrolled_at' => now(),
            'last_verified_at' => now(),
            'last_match_score' => 91.5,
            'verification_count' => 4,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.employees'))
            ->assertOk()
            ->assertSee('data-open-employee-assignment')
            ->assertSee('Data pengenalan wajah')
            ->assertSee('data-open-face-profile')
            ->assertSee('data-face-status="registered"', false)
            ->assertSee('91.5%', false);
    }

    public function test_user_management_can_filter_admin_and_employee_accounts(): void
    {
        $admin = User::factory()->create(['employee_id' => 'ADMIN-FILTER', 'role' => 'admin', 'name' => 'Admin Filter']);
        $employee = User::factory()->create(['employee_id' => 'EMP-FILTER', 'role' => 'employee', 'name' => 'Pegawai Filter']);

        $this->actingAs($admin)->get(route('admin.users', ['role' => 'admin']))
            ->assertOk()->assertSee('ADMIN-FILTER')->assertDontSee('EMP-FILTER');
        $this->actingAs($admin)->get(route('admin.users', ['role' => 'employee']))
            ->assertOk()->assertSee('EMP-FILTER')->assertDontSee('ADMIN-FILTER')
            ->assertSee('data-open-user-edit')
            ->assertSee('data-open-user-delete');
        $this->actingAs($admin)->get(route('admin.users', ['role' => 'all']))
            ->assertOk()->assertSee('ADMIN-FILTER')->assertSee('EMP-FILTER');
    }

    public function test_admin_can_edit_and_delete_employee_accounts_from_user_management(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-CRUD',
            'role' => 'admin',
        ]);
        $employee = User::factory()->create([
            'employee_id' => 'EMP-CRUD',
            'name' => 'Pegawai Lama',
            'role' => 'employee',
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.update', $employee), [
                'employee_id' => 'EMP-CRUD-UPDATED',
                'name' => 'Pegawai Baru',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'employee_id' => 'EMP-CRUD-UPDATED',
            'name' => 'Pegawai Baru',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.users.delete', $employee))
            ->assertRedirect();

        $this->assertDatabaseMissing('users', ['id' => $employee->id]);
    }

    public function test_employee_with_face_profile_can_be_deleted_after_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        FaceProfile::create([
            'user_id' => $employee->id,
            'embedding' => [0.1, 0.2],
            'model_version' => 'test-v1',
            'consent_at' => now(),
            'enrolled_at' => now(),
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.users.delete', $employee))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('users', ['id' => $employee->id]);
        $this->assertDatabaseMissing('face_profiles', ['user_id' => $employee->id]);
    }

    public function test_admin_can_filter_accounts_by_face_registration_status(): void
    {
        $admin = User::factory()->create([
            'employee_id' => 'ADMIN-FACE-FILTER',
            'role' => 'admin',
        ]);
        $registered = User::factory()->create([
            'employee_id' => 'EMP-FACE-YES',
            'name' => 'Pegawai Wajah Terdaftar',
            'role' => 'employee',
        ]);
        $unregistered = User::factory()->create([
            'employee_id' => 'EMP-FACE-NO',
            'name' => 'Pegawai Belum Terdaftar',
            'role' => 'employee',
        ]);

        FaceProfile::create([
            'user_id' => $registered->id,
            'embedding' => [0.1, 0.2, 0.3],
            'model_version' => 'test-v1',
            'consent_at' => now(),
            'enrolled_at' => now(),
            'verification_count' => 2,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users', ['role' => 'employee', 'face' => 'registered']))
            ->assertOk()
            ->assertSee('EMP-FACE-YES')
            ->assertDontSee('EMP-FACE-NO')
            ->assertSee('Wajah terdaftar');

        $this->actingAs($admin)
            ->get(route('admin.users', ['role' => 'employee', 'face' => 'unregistered']))
            ->assertOk()
            ->assertSee('EMP-FACE-NO')
            ->assertDontSee('EMP-FACE-YES')
            ->assertSee('Belum terdaftar');
    }
}
