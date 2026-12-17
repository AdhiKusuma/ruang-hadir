<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Office;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityGuardFlexibleShiftTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_guard_can_finish_an_overnight_shift_without_being_late(): void
    {
        Setting::create(['key' => 'face_recognition_enabled', 'value' => 'false']);
        $office = Office::query()->where('office_code', '000000')->firstOrFail();
        $guard = User::factory()->create(['role' => 'employee', 'department' => 'Satpam', 'office_id' => $office->id]);
        $this->travelTo(Carbon::parse('2026-12-17 23:00:00', 'Asia/Jakarta'));

        $this->actingAs($guard)->post(route('attendance.store'), [
            'action' => 'CHECK_IN', 'latitude' => $office->latitude, 'longitude' => $office->longitude,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $guard->employee_id, 'attendance_date' => '2026-12-17',
            'action' => 'CHECK_IN', 'attendance_status' => 'ON_TIME',
        ]);

        $this->travelTo(Carbon::parse('2026-12-18 07:00:00', 'Asia/Jakarta'));
        $this->actingAs($guard)->get(route('employee.dashboard'))
            ->assertOk()
            ->assertViewHas('state', fn (array $state) => $state['check_in']?->attendance_date->toDateString() === '2026-12-17' && ! $state['check_out']);
        $this->actingAs($guard)->post(route('attendance.store'), [
            'action' => 'CHECK_OUT', 'latitude' => $office->latitude, 'longitude' => $office->longitude,
        ])->assertSessionHasNoErrors();

        $checkOut = Attendance::query()->where('employee_id', $guard->employee_id)->where('action', 'CHECK_OUT')->firstOrFail();
        $this->assertSame('2026-12-17', $checkOut->attendance_date->toDateString());
        $this->assertSame('2026-12-18 07:00:00', $checkOut->logged_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('attendance_daily_facts', [
            'employee_id' => $guard->employee_id, 'attendance_date' => '2026-12-17',
            'work_status' => 'PRESENT', 'arrival_status' => 'ON_TIME', 'late_minutes' => 0,
            'worked_minutes' => 480,
        ]);
        $rows = app(AdminReportService::class)->attendanceReportRows(
            Carbon::parse('2026-12-17'), Carbon::parse('2026-12-17'),
        );
        $row = $rows->first(fn (array $row) => $row['user']->id === $guard->id);
        $this->assertSame('complete', $row['status']);
        $this->assertSame(0, $row['late_minutes']);
    }

    public function test_security_guard_keeps_geofence_and_regular_employee_keeps_late_rule(): void
    {
        Setting::create(['key' => 'face_recognition_enabled', 'value' => 'false']);
        $office = Office::query()->where('office_code', '000000')->firstOrFail();
        $guard = User::factory()->create(['role' => 'employee', 'department' => 'Satpam', 'office_id' => $office->id]);
        $regular = User::factory()->create(['role' => 'employee', 'department' => 'Teller', 'office_id' => $office->id]);
        $this->travelTo(Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta'));

        $this->actingAs($guard)->post(route('attendance.store'), [
            'action' => 'CHECK_OUT', 'latitude' => $office->latitude, 'longitude' => $office->longitude,
        ])->assertSessionHasErrors('attendance');
        $this->actingAs($guard)->post(route('attendance.store'), [
            'action' => 'CHECK_IN', 'latitude' => 0, 'longitude' => 0,
        ])->assertSessionHasErrors('attendance');
        $this->actingAs($regular)->post(route('attendance.store'), [
            'action' => 'CHECK_IN', 'latitude' => $office->latitude, 'longitude' => $office->longitude,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $regular->employee_id, 'action' => 'CHECK_IN', 'attendance_status' => 'LATE',
        ]);
    }
}
