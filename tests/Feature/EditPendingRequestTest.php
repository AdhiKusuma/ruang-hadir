<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditPendingRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_edit_pending_correction_without_creating_another_request(): void
    {
        $user = User::factory()->create(['role' => 'employee']);
        $row = $this->makeRequest($user);
        $this->actingAs($user)->get(route('employee.dashboard'))->assertOk()->assertSee('data-edit-request=', false)->assertSee('Simpan perubahan');
        $this->actingAs($user)->patch(route('employee.requests.update', $row), [
            'start_date' => '2026-12-09', 'reason' => 'Jam masuk diperbaiki',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:34',
        ])->assertSessionHasNoErrors()->assertRedirect(route('employee.dashboard').'#requests');
        $this->assertDatabaseCount('attendance_requests', 1);
        $this->assertDatabaseHas('attendance_requests', ['id' => $row->id, 'status' => 'PENDING', 'reason' => 'Jam masuk diperbaiki', 'correction_time_in' => '07:34']);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_other_employee_and_reviewed_requests_cannot_be_edited(): void
    {
        $user = User::factory()->create(['role' => 'employee']);
        $other = User::factory()->create(['role' => 'employee']);
        $row = $this->makeRequest($user);
        $url = route('employee.requests.update', $row);
        $this->actingAs($other)->patch($url, [])->assertForbidden();
        foreach (['APPROVED', 'REJECTED'] as $status) {
            $row->update(['status' => $status]);
            $this->actingAs($user)->patch($url, [])->assertSessionHasErrors('request');
            $this->assertSame('Awal', $row->fresh()->reason);
        }
    }

    public function test_dinas_luar_range_is_validated_when_editing(): void
    {
        $user = User::factory()->create(['role' => 'employee']);
        $row = $this->makeRequest($user);
        $row->update(['request_type' => 'DINAS_LUAR']);
        $this->actingAs($user)->patch(route('employee.requests.update', $row), [
            'start_date' => '2026-12-07', 'end_date' => '2026-12-12', 'reason' => 'Dinas',
        ])->assertSessionHasErrors('end_date');
        $this->assertSame('Awal', $row->fresh()->reason);
    }

    private function makeRequest(User $user): AttendanceRequest
    {
        return AttendanceRequest::create([
            'request_id' => (string) str()->uuid(), 'employee_id' => $user->employee_id,
            'employee_name' => $user->name, 'submitted_at' => now(), 'attendance_date' => '2026-12-09',
            'request_type' => 'ATTENDANCE_ERROR', 'status' => 'PENDING', 'reason' => 'Awal',
        ]);
    }
}
