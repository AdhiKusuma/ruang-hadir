<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\User;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceReportSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_matches_status_filter_with_real_attendance_and_synthetic_leave_times(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['CUTI', 'SAKIT', 'DINAS_LUAR'] as $type) {
            $employee = User::factory()->create(['role' => 'employee', 'active' => true]);
            foreach (['2026-12-18', '2026-12-21'] as $date) {
                AttendanceRequest::create(['request_id' => $type.'-'.$date,
                    'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                    'submitted_at' => now(), 'attendance_date' => $date, 'request_type' => $type, 'status' => 'APPROVED']);
            }
        }
        $complete = User::factory()->create(['role' => 'employee', 'active' => true]);
        $inOnly = User::factory()->create(['role' => 'employee', 'active' => true]);
        $outOnly = User::factory()->create(['role' => 'employee', 'active' => true]);
        User::factory()->create(['role' => 'employee', 'active' => true]);
        foreach ([[$complete, 'CHECK_IN', '07:30'], [$complete, 'CHECK_OUT', '16:00'],
            [$inOnly, 'CHECK_IN', '09:00'], [$outOnly, 'CHECK_OUT', '16:00']] as [$employee, $action, $time]) {
            Attendance::create(['employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                'attendance_date' => '2026-12-18', 'logged_at' => '2026-12-18 '.$time, 'action' => $action,
                'source' => 'browser-geolocation']);
        }
        $this->actingAs($admin);
        foreach ([false, true] as $withFacts) {
            if ($withFacts) app(AttendanceFactService::class)->refreshRange('2026-12-18', '2026-12-21');
            $query = ['from' => '2026-12-18', 'to' => '2026-12-18'];
            $this->get(route('admin.attendance', $query))->assertOk()
                ->assertViewHas('summary', fn ($summary) => $summary === [
                    'rows' => 7, 'checked_in' => 3, 'complete' => 1, 'late' => 1, 'absent' => 1,
                ]);
            foreach (['present' => 3, 'complete' => 1, 'late' => 1, 'absent' => 1, 'leave' => 3] as $status => $count) {
                $this->get(route('admin.attendance', array_merge($query, ['status' => $status])))
                    ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === $count);
            }
            $future = ['from' => '2026-12-21', 'to' => '2026-12-21'];
            $this->get(route('admin.attendance', $future))->assertOk()
                ->assertViewHas('summary', fn ($summary) => $summary['checked_in'] === 0 && $summary['complete'] === 0);
            $this->get(route('admin.attendance', array_merge($future, ['status' => 'present'])))
                ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
            $this->get(route('admin.attendance', array_merge($future, ['status' => 'leave'])))
                ->assertOk()->assertViewHas('rows', fn ($rows) => $rows->total() === 3);
        }
    }
}
