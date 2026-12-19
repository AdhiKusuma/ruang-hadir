<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\Attendance;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CorrectionDateRangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 18));
    }

    private function payload(array $values = []): array
    {
        return array_merge([
            'attendance_date' => '2026-12-14', 'end_date' => '2026-12-16',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:30', 'reason' => 'Perangkat bermasalah',
        ], $values);
    }

    public function test_range_creates_daily_pending_requests_and_approval_changes_only_its_date(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($employee)->post(route('employee.requests.correction'), $this->payload())->assertSessionHasNoErrors();
        $rows = AttendanceRequest::orderBy('attendance_date')->get();
        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16'], $rows->map(fn ($r) => $r->attendance_date->toDateString())->all());
        $this->assertSame(3, $rows->pluck('request_id')->unique()->count());
        $this->assertSame(['PENDING'], $rows->pluck('status')->unique()->values()->all());
        $this->assertDatabaseCount('attendances', 0);
        $this->actingAs($admin)->post(route('admin.requests.approve', $rows[1]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', ['employee_id' => $employee->employee_id, 'attendance_date' => '2026-12-15', 'action' => 'CHECK_IN']);
        $this->assertSame(2, AttendanceRequest::where('status', 'PENDING')->count());
    }

    public function test_duplicate_overlap_rejects_whole_batch_but_separate_clock_out_is_allowed(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post(route('employee.requests.correction'), $this->payload())->assertSessionHasNoErrors();
        $this->post(route('employee.requests.correction'), $this->payload(['attendance_date' => '2026-12-13']))->assertSessionHasErrors('attendance_date');
        $this->assertDatabaseCount('attendance_requests', 3);
        $this->post(route('employee.requests.correction'), $this->payload([
            'correction_action' => 'CHECK_OUT', 'correction_time_out' => '16:00',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_requests', 6);
        $this->post(route('employee.requests.correction'), $this->payload([
            'correction_action' => 'BOTH', 'correction_time_out' => '16:00',
        ]))->assertSessionHasErrors('attendance_date');
        $this->assertDatabaseCount('attendance_requests', 6);
    }

    public function test_invalid_ranges_and_missing_times_do_not_write_requests(): void
    {
        $this->actingAs(User::factory()->create());
        foreach ([
            ['end_date' => '2026-12-13'], ['end_date' => '2026-12-19'],
            ['attendance_date' => '2026-11-01', 'end_date' => '2026-12-02'],
            ['correction_time_in' => null],
        ] as $values) {
            $this->post(route('employee.requests.correction'), $this->payload($values))->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('attendance_requests', 0);
        // A legacy single-date submission still works.
        $this->post(route('employee.requests.correction'), $this->payload(['end_date' => null]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_requests', 1);
    }

    public function test_replacing_one_attachment_keeps_shared_file_for_other_dates(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->post(route('employee.requests.correction'), $this->payload([
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasNoErrors();
        $rows = AttendanceRequest::orderBy('id')->get();
        $sharedPath = $rows[0]->attachment_path;
        $this->assertSame(1, $rows->pluck('attachment_path')->unique()->count());
        $this->patch(route('employee.requests.update', $rows[0]), [
            'start_date' => '2026-12-14', 'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:30',
            'reason' => 'Bukti baru', 'attachment' => UploadedFile::fake()->create('baru.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($sharedPath);
        $this->assertSame($sharedPath, $rows[1]->fresh()->attachment_path);
        Storage::disk('local')->assertExists($rows[0]->fresh()->attachment_path);
    }
    public function test_future_date_validation_has_indonesian_message_even_without_translation_files(): void
    {
        $this->app->setLocale('id');
        $this->actingAs(User::factory()->create());
        $this->post(route('employee.requests.correction'), $this->payload(['end_date' => '2026-12-19']))
            ->assertSessionHasErrors(['end_date' => 'Tanggal akhir koreksi tidak boleh melebihi 18/12/2026 (tanggal server, Asia/Jakarta).']);
        $this->assertDatabaseCount('attendance_requests', 0);
    }

    public function test_today_is_accepted_at_wib_midnight_even_when_app_timezone_is_utc(): void
    {
        config(['app.timezone' => 'UTC', 'attendance.timezone' => 'Asia/Jakarta']);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 00:05:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create());
        $this->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-18', 'end_date' => '2026-12-18',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendance_requests', ['attendance_date' => '2026-12-18']);
    }

    public function test_reported_november_range_is_accepted_on_december_eighteenth(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 15:35:11', 'Asia/Jakarta'));
        $this->app->setLocale('id');
        $this->actingAs(User::factory()->create());
        $this->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-11-21', 'end_date' => '2026-11-25',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(['2026-11-21', '2026-11-23', '2026-11-24', '2026-11-25'],
            AttendanceRequest::orderBy('attendance_date')->get()->map(fn ($r) => $r->attendance_date->toDateString())->all());
    }

    public function test_range_skips_weekly_rest_days_and_holidays_and_bulk_approval_only_creates_workday_attendance(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        Holiday::create(['holiday_date' => '2026-12-15', 'name' => 'Libur uji', 'active' => true]);
        $this->actingAs($employee)->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-12', 'end_date' => '2026-12-16',
            'correction_action' => 'BOTH', 'correction_time_out' => '16:00',
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', fn ($text) => str_contains($text, '2 hari libur dilewati'));
        $this->assertSame(['2026-12-12', '2026-12-14', '2026-12-16'],
            AttendanceRequest::orderBy('attendance_date')->get()->map(fn ($row) => $row->attendance_date->toDateString())->all());
        $this->actingAs($admin)->post(route('admin.requests.approve-all'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendances', 6);
        foreach (['2026-12-13', '2026-12-15'] as $day) {
            $this->assertDatabaseMissing('attendances', ['employee_id' => $employee->employee_id, 'attendance_date' => $day]);
        }
        $this->assertSame(3, AttendanceRequest::where('status', 'APPROVED')->count());
    }

    public function test_range_without_workdays_is_rejected_before_storing_its_attachment(): void
    {
        Storage::fake('local');
        Holiday::create(['holiday_date' => '2026-12-14', 'name' => 'Libur uji', 'active' => true]);
        $this->actingAs(User::factory()->create())->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-13', 'end_date' => '2026-12-14',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasErrors('attendance_date');
        $this->assertDatabaseCount('attendance_requests', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_pending_holiday_rows_from_old_ranges_cannot_create_or_overwrite_attendance(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach ([true, false] as $withBatchId) {
            $employee = User::factory()->create();
            $batch = (string) str()->uuid();
            $rows = [];
            foreach (['2026-12-12', '2026-12-13'] as $day) {
                $rows[] = AttendanceRequest::create([
                    'request_id' => $withBatchId ? 'CORR-'.$batch.'-'.$day : 'LEGACY-'.$employee->id.'-'.$day,
                    'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                    'attendance_date' => $day, 'start_date' => $day, 'end_date' => $day, 'submitted_at' => now(),
                    'request_type' => 'ATTENDANCE_ERROR', 'status' => 'PENDING',
                    'correction_action' => 'BOTH', 'correction_time_in' => '07:45', 'correction_time_out' => '16:00',
                    'reason' => 'Koreksi rentang lama',
                ]);
            }
            $realIn = Attendance::create(['employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                'attendance_date' => '2026-12-13', 'logged_at' => '2026-12-13 09:00:00', 'action' => 'CHECK_IN',
                'source' => 'browser-geolocation']);
            $before = $realIn->fresh()->getAttributes();
            $this->actingAs($admin)->post(route('admin.requests.approve', $rows[1]))->assertSessionHasErrors('request');
            $this->assertSame('PENDING', $rows[1]->fresh()->status);
            $this->assertSame($before, $realIn->fresh()->getAttributes());
            $this->assertDatabaseMissing('attendances', ['employee_id' => $employee->employee_id,
                'attendance_date' => '2026-12-13', 'action' => 'CHECK_OUT']);
            $this->post(route('admin.requests.approve-all'))->assertSessionHasNoErrors()
                ->assertSessionHas('success', fn ($text) => str_contains($text, 'gagal diproses'));
            $this->assertSame('PENDING', $rows[1]->fresh()->status);
            $this->assertSame('APPROVED', $rows[0]->fresh()->status);
        }
    }

    public function test_explicit_single_day_correction_can_still_correct_actual_work_on_a_day_off(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($employee)->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-13', 'end_date' => null,
        ]))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.requests.approve', AttendanceRequest::firstOrFail()))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'action' => 'CHECK_IN']);
    }

    public function test_regular_employee_range_still_skips_sunday_when_global_schedule_is_active(): void
    {
        WorkSchedule::updateOrCreate(['weekday' => 7], ['active' => true, 'clock_in' => '08:00', 'clock_out' => '13:00']);
        $this->actingAs(User::factory()->create())->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-12', 'end_date' => '2026-12-14',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_requests', 2);
        $this->assertDatabaseMissing('attendance_requests', ['attendance_date' => '2026-12-13']);
    }

    public function test_guard_range_includes_sunday_and_approval_preserves_its_attendance(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'department' => 'Satpam']);
        $admin = User::factory()->create(['role' => 'admin']);
        Holiday::create(['holiday_date' => '2026-12-14', 'name' => 'Libur uji Satpam', 'active' => true]);
        $this->actingAs($employee)->post(route('employee.requests.correction'), $this->payload([
            'attendance_date' => '2026-12-12', 'end_date' => '2026-12-14',
            'correction_action' => 'BOTH', 'correction_time_out' => '16:00',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_requests', 3);
        $this->actingAs($admin)->post(route('admin.requests.approve-all'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendances', 6);
        $this->assertDatabaseHas('attendances', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'action' => 'CHECK_IN', 'source' => 'attendance-error-approved']);
        $this->assertDatabaseHas('attendances', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'action' => 'CHECK_OUT', 'source' => 'attendance-error-approved']);
        $this->assertDatabaseHas('attendances', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-14', 'action' => 'CHECK_IN', 'source' => 'attendance-error-approved']);
    }

}
