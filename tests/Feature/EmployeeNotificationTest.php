<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AttendanceRequest;
use App\Models\Notification;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcements_and_reviewed_requests_reach_only_the_intended_employee(): void
    {
        $office = Office::create(['branch_name' => 'Pusat', 'office_name' => 'Pusat']);
        $otherOffice = Office::create(['branch_name' => 'Cabang', 'office_name' => 'Cabang']);
        $employee = User::factory()->create(['employee_id' => 'N-001', 'office_id' => $office->id]);
        $other = User::factory()->create(['employee_id' => 'N-002', 'office_id' => $otherOffice->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $announcement = Announcement::create(['title' => 'Informasi Pusat', 'body' => 'Pemberitahuan untuk Pusat', 'office_id' => $office->id, 'active' => true, 'published_at' => now()]);
        $review = AttendanceRequest::create([
            'request_id' => 'REQ-N-001', 'submitted_at' => now(), 'attendance_date' => now()->toDateString(),
            'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'request_type' => 'CUTI', 'status' => 'REJECTED', 'admin_note' => 'Jadwal penuh', 'reviewed_at' => now(),
        ]);
        Notification::deliver($employee->id, 'announcement', $announcement->id, 'Informasi Pusat', 'Pemberitahuan untuk Pusat');
        Notification::deliver($employee->id, 'request', $review->id, 'Pengajuan Cuti ditolak', 'Pengajuan Cuti ditolak. Alasan: Jadwal penuh');

        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertSee('Informasi Pusat')->assertSee('Pengajuan Cuti ditolak')->assertSee('Jadwal penuh');
        $this->actingAs($other)->get(route('employee.dashboard'))
            ->assertOk()->assertDontSee('Informasi Pusat')->assertDontSee('Pengajuan Cuti ditolak');
        $this->actingAs($other)->post(route('employee.notifications.read', ['kind' => 'announcement', 'id' => $announcement->id]))->assertNotFound();
        $this->actingAs($other)->post(route('employee.notifications.read', ['kind' => 'request', 'id' => $review->id]))->assertNotFound();

        $this->actingAs($employee)->post(route('employee.notifications.read', ['kind' => 'announcement', 'id' => $announcement->id]))->assertRedirect(route('employee.dashboard', ['announcement' => $announcement->id]).'#home');
        $this->assertDatabaseHas('notifications', ['user_id' => $employee->id, 'kind' => 'announcement', 'source_id' => $announcement->id]);
        $this->actingAs($employee)->post(route('employee.notifications.read', ['kind' => 'request', 'id' => $review->id]))->assertRedirect(route('employee.dashboard').'#requests');
        $this->assertSame(2, Notification::query()->where('user_id', $employee->id)->whereNotNull('read_at')->count());

        $this->actingAs($admin)->delete(route('admin.announcements.delete', $announcement))->assertRedirect();
        $this->assertDatabaseHas('announcements', ['id' => $announcement->id, 'active' => false]);
        $this->actingAs($employee)->get(route('employee.dashboard'))->assertDontSee('Informasi Pusat');
    }
}
