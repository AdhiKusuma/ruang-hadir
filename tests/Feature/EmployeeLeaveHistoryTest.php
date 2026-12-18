<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeLeaveHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function leave(User $user, array $values = []): AttendanceRequest
    {
        return AttendanceRequest::create(array_merge([
            'request_id' => 'REQ-'.uniqid(), 'employee_id' => $user->employee_id,
            'employee_name' => $user->name, 'submitted_at' => now(),
            'attendance_date' => '2026-12-02', 'start_date' => '2026-12-02', 'end_date' => '2026-12-15',
            'request_type' => 'CUTI', 'status' => 'APPROVED', 'reason' => 'Cuti umroh',
        ], $values));
    }

    public function test_approved_leave_populates_every_date_without_creating_attendance_or_duplicate_history_rows(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $this->leave($user);
        $this->leave($user, ['attendance_date' => '2026-12-04', 'start_date' => '2026-12-04', 'end_date' => '2026-12-04']);
        Attendance::create([
            'employee_id' => $user->employee_id, 'employee_name' => $user->name,
            'attendance_date' => '2026-12-04', 'logged_at' => '2026-12-04 07:30:00', 'action' => 'CHECK_IN',
        ]);
        $this->actingAs($user)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('historyLeaveByDate', fn ($days) => $days->count() === 12 && $days->has('2026-12-15'))
            ->assertSee('data-history-category="leave"', false)
            ->assertSee('18 catatan')
            ->assertDontSee('Belum ada riwayat kehadiran.');
        $this->assertDatabaseCount('attendances', 1);
    }

    public function test_history_clips_overlapping_ranges_and_excludes_unapproved_and_other_employee_requests(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->leave($user, ['attendance_date' => '2026-10-01', 'start_date' => '2026-10-01', 'end_date' => '2026-10-20']);
        $this->leave($user, ['attendance_date' => '2026-12-17', 'start_date' => '2026-12-17', 'end_date' => '2026-12-20']);
        $this->leave($user, ['status' => 'PENDING']);
        $this->leave($user, ['status' => 'REJECTED']);
        $this->leave($other);
        $this->actingAs($user)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('historyLeaveByDate', fn ($days) => $days->keys()->sort()->values()->all() === [
                '2026-10-19', '2026-10-20', '2026-12-17', '2026-12-18',
            ]);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_missing_workdays_today_holidays_and_partial_attendance_have_distinct_statuses(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        \App\Models\Holiday::create(['holiday_date' => '2026-12-16', 'name' => 'Libur uji', 'active' => true]);
        Attendance::create([
            'employee_id' => $user->employee_id, 'employee_name' => $user->name,
            'attendance_date' => '2026-12-15', 'logged_at' => '2026-12-15 07:30:00', 'action' => 'CHECK_IN',
        ]);
        $response = $this->actingAs($user)->get(route('employee.dashboard'))->assertOk();
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/data-history-date="2026-12-18" data-history-category="missing">.*?Belum absen/s', $html);
        $this->assertMatchesRegularExpression('/data-history-date="2026-12-17" data-history-category="missing">.*?Tidak absen/s', $html);
        $this->assertMatchesRegularExpression('/data-history-date="2026-12-16" data-history-category="all">.*?Libur/s', $html);
        $this->assertMatchesRegularExpression('/data-history-date="2026-12-15" data-history-category="incomplete">.*?Belum clock out/s', $html);
        $this->assertStringNotContainsString('data-history-date="2026-12-19"', $html);
        $this->assertDatabaseCount('attendances', 1);

        $user->update(['department' => 'Satpam']);
        $this->actingAs($user->fresh())->get(route('employee.dashboard'))->assertOk()
            ->assertSee('Tidak ada shift tercatat')->assertDontSee('data-history-category="missing"', false);
    }
    public function test_month_filter_limits_rows_to_selected_month_and_keeps_dashboard_statistics_independent(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $this->leave($user, ['attendance_date' => '2026-11-02', 'start_date' => '2026-11-02', 'end_date' => '2026-11-03']);
        $response = $this->actingAs($user)->get(route('employee.dashboard', ['history_month' => '2026-11']))
            ->assertOk()->assertViewHas('historyMonth', '2026-11')->assertSee('30 catatan')
            ->assertSee('data-history-date="2026-11-02" data-history-category="leave"', false)
            ->assertDontSee('data-history-date="2026-12-01"', false);
        $this->actingAs($user)->get(route('employee.dashboard', ['history_month' => '2027-01']))
            ->assertSessionHasErrors('history_month');
        $this->actingAs($user)->get(route('employee.dashboard', ['history_month' => 'invalid']))
            ->assertSessionHasErrors('history_month');
    }

    public function test_holidays_within_leave_range_keep_holiday_status_and_follow_work_schedule(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $this->leave($user);
        \App\Models\Holiday::create(['holiday_date' => '2026-12-10', 'name' => 'Libur uji', 'active' => true]);
        $response = $this->actingAs($user)->get(route('employee.dashboard'))->assertOk();
        $response->assertViewHas('historyLeaveByDate', fn ($days) => !$days->has('2026-12-13') && !$days->has('2026-12-10') && $days->has('2026-12-12'));
        $html = $response->getContent();
        foreach (['2026-12-13', '2026-12-10'] as $day) {
            $this->assertMatchesRegularExpression('/data-history-date="'.$day.'" data-history-category="all">(?:(?!<\/tr>).)*history-status holiday">Libur/s', $html);
        }
        \App\Models\WorkSchedule::updateOrCreate(['weekday' => 7], ['active' => true, 'clock_in' => '07:45', 'clock_out' => '16:00']);
        $this->actingAs($user)->get(route('employee.dashboard'))->assertOk()
            ->assertViewHas('historyLeaveByDate', fn ($days) => $days->has('2026-12-13'));
        $this->assertSame('APPROVED', AttendanceRequest::first()->status);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_current_month_is_valid_at_month_boundary_and_invalid_month_messages_are_readable(): void
    {
        $this->app->setLocale('id');
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01 00:05:00', 'Asia/Jakarta'));
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('employee.dashboard', ['history_month' => '2027-01']))
            ->assertOk()->assertSessionHasNoErrors()->assertViewHas('historyMonth', '2027-01');
        $this->get(route('employee.dashboard', ['history_month' => '2026-12']))->assertOk();
        $this->get(route('employee.dashboard', ['history_month' => '2027-02']))
            ->assertSessionHasErrors(['history_month' => 'Bulan riwayat tidak boleh melebihi bulan berjalan.']);
        $this->get(route('employee.dashboard', ['history_month' => '2027-13']))
            ->assertSessionHasErrors(['history_month' => 'Bulan riwayat tidak valid. Pilih bulan dan tahun yang tersedia.']);
    }

}
