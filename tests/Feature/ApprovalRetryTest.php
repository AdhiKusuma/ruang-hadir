<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\Notification;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ApprovalRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_future_correction_cannot_be_approved_individually_or_in_bulk(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $past = $this->submission($employee);
        $future = $this->submission($employee);
        $future->update(['attendance_date' => '2026-12-25']);
        $before = $future->fresh()->getAttributes();
        $this->actingAs($admin)->post(route('admin.requests.approve', $future))->assertSessionHasErrors('request');
        $this->assertSame($before, $future->fresh()->getAttributes());
        $this->assertDatabaseCount('attendances', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->post(route('admin.requests.approve-all'))->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($text) => str_contains($text, '1 pengajuan berhasil disetujui.') && str_contains($text, '1 pengajuan gagal diproses'));
        $this->assertSame('APPROVED', $past->fresh()->status);
        $this->assertSame($before, $future->fresh()->getAttributes());
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseMissing('attendances', ['attendance_date' => '2026-12-25']);
    }

    private function submission(User $employee): AttendanceRequest
    {
        return AttendanceRequest::create([
            'request_id' => (string) str()->uuid(), 'employee_id' => $employee->employee_id,
            'employee_name' => $employee->name, 'attendance_date' => '2026-12-15', 'submitted_at' => now(),
            'request_type' => 'ATTENDANCE_ERROR', 'correction_action' => 'CHECK_IN',
            'correction_time_in' => '07:30', 'reason' => 'Lupa absen', 'status' => 'PENDING',
        ]);
    }

    public function test_repeated_approval_redirects_with_message_and_does_not_reapply_correction_or_notification(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $row = $this->submission($employee);
        $this->actingAs($admin)->from(route('admin.approvals'))->post(route('admin.requests.approve', $row))->assertSessionHasNoErrors();
        $attendance = Attendance::firstOrFail()->getAttributes();
        $review = $row->fresh()->getAttributes();
        $notification = Notification::where('source_id', $row->id)->where('kind', 'request')->firstOrFail();
        $notification->markRead();
        $notificationBefore = $notification->fresh()->getAttributes();
        $this->post(route('admin.requests.approve', $row))
            ->assertRedirect(route('admin.approvals', ['approval_status' => 'APPROVED', 'approval_selected' => $row->id]))
            ->assertSessionHas('success', 'Pengajuan ini sudah disetujui sebelumnya. Data tidak diproses ulang.');
        $this->assertDatabaseCount('attendances', 1);
        $this->assertSame($attendance, Attendance::first()->getAttributes());
        $this->assertSame($review, $row->fresh()->getAttributes());
        $this->assertSame($notificationBefore, $notification->fresh()->getAttributes());
    }

    public function test_rejection_and_later_approval_attempt_do_not_change_reviewed_status(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $row = $this->submission($employee);
        $this->actingAs($admin)->post(route('admin.requests.reject', $row), ['admin_note' => 'Bukti belum sesuai'])->assertSessionHasNoErrors();
        $reviewed = $row->fresh()->getAttributes();
        foreach (['admin.requests.reject', 'admin.requests.approve'] as $route) {
            $this->post(route($route, $row))->assertRedirect(route('admin.approvals', ['approval_status' => 'REJECTED', 'approval_selected' => $row->id]))
                ->assertSessionHas('success', 'Pengajuan ini sudah ditolak sebelumnya. Data tidak diproses ulang.');
        }
        $this->assertSame($reviewed, $row->fresh()->getAttributes());
        $this->assertDatabaseCount('attendances', 0);
        $this->assertSame(1, Notification::where('kind', 'request')->where('source_id', $row->id)->count());
    }

    public function test_failed_correction_rolls_back_its_attendance_writes_and_keeps_request_pending(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $row = $this->submission($employee);
        $service = Mockery::mock(AttendanceService::class);
        $service->shouldReceive('applyCorrection')->once()->andReturnUsing(function ($request): void {
            Attendance::create([
                'attendance_date' => '2026-12-15', 'logged_at' => '2026-12-15 07:30:00',
                'employee_id' => $request->employee_id, 'employee_name' => $request->employee_name, 'action' => 'CHECK_IN',
            ]);
            throw new \RuntimeException('Koreksi gagal diuji');
        });
        $this->app->instance(AttendanceService::class, $service);
        $this->actingAs($admin)->post(route('admin.requests.approve', $row))->assertSessionHasErrors('request');
        $this->assertSame('PENDING', $row->fresh()->status);
        $this->assertDatabaseCount('attendances', 0);
        $this->assertSame(0, Notification::where('kind', 'request')->where('source_id', $row->id)->count());
    }
}
