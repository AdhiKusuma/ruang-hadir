<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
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
        $this->assertSame(['2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24', '2026-11-25'],
            AttendanceRequest::orderBy('attendance_date')->get()->map(fn ($r) => $r->attendance_date->toDateString())->all());
    }

}
