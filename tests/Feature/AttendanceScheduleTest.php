<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AdminReportService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendanceScheduleTest extends TestCase
{
    use RefreshDatabase;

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
            'admin.reports',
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

    public function test_admin_settings_update_default_hours_without_overwriting_custom_days(): void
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

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'geofence_enabled' => '1',
                'default_clock_in' => '08:00',
                'default_clock_out' => '17:00',
                'face_match_threshold' => '50',
                'token_days' => '60',
                'theme_colors' => ['#202022'],
                'sidebar_colors' => ['#FFFFFF'],
                'login_colors' => ['#F5F5F7'],
                'support_contacts' => [],
            ])
            ->assertRedirect();

        $this->assertSame('08:00', substr((string) WorkSchedule::query()->where('weekday', 1)->value('clock_in'), 0, 5));
        $this->assertSame('17:00', substr((string) WorkSchedule::query()->where('weekday', 1)->value('clock_out'), 0, 5));
        $this->assertSame('12:00', substr((string) WorkSchedule::query()->where('weekday', 6)->value('clock_out'), 0, 5));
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

    public function test_user_management_can_filter_admin_and_employee_accounts(): void
    {
        $admin = User::factory()->create(['employee_id' => 'ADMIN-FILTER', 'role' => 'admin', 'name' => 'Admin Filter']);
        $employee = User::factory()->create(['employee_id' => 'EMP-FILTER', 'role' => 'employee', 'name' => 'Pegawai Filter']);

        $this->actingAs($admin)->get(route('admin.users', ['role' => 'admin']))
            ->assertOk()->assertSee('ADMIN-FILTER')->assertDontSee('EMP-FILTER');
        $this->actingAs($admin)->get(route('admin.users', ['role' => 'employee']))
            ->assertOk()->assertSee('EMP-FILTER')->assertDontSee('ADMIN-FILTER');
        $this->actingAs($admin)->get(route('admin.users', ['role' => 'all']))
            ->assertOk()->assertSee('ADMIN-FILTER')->assertSee('EMP-FILTER');
    }
}
