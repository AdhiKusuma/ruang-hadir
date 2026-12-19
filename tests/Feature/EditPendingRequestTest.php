<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EditPendingRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_correction_cannot_be_moved_to_a_future_date(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-19 00:05:00', 'Asia/Jakarta'));
        config(['app.timezone' => 'UTC', 'attendance.timezone' => 'Asia/Jakarta']);
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'employee']);
        $row = $this->makeRequest($user);
        $before = $row->fresh()->getAttributes();
        $this->actingAs($user)->patch(route('employee.requests.update', $row), [
            'start_date' => '2026-12-25', 'reason' => 'Koreksi salah tanggal',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:45',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('start_date');
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertDatabaseCount('attendances', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->patch(route('employee.requests.update', $row), [
            'start_date' => '2026-12-19', 'reason' => 'Koreksi hari ini',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:45',
        ])->assertSessionHasNoErrors();
    }

    public function test_request_attachments_accept_four_megabytes_and_reject_more_than_five(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'employee']);
        $this->actingAs($user);

        $this->post(route('employee.requests.general'), [
            'request_type' => 'KLAIM', 'start_date' => '2026-12-15',
            'reason' => 'Bukti biaya',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 4096, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $general = AttendanceRequest::where('request_type', 'KLAIM')->firstOrFail();
        Storage::disk('local')->assertExists($general->attachment_path);

        $this->post(route('employee.requests.correction'), [
            'attendance_date' => '2026-12-15', 'correction_action' => 'CHECK_IN',
            'correction_time_in' => '07:45', 'reason' => 'Koreksi jam masuk',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 4096, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $correction = AttendanceRequest::where('request_type', 'ATTENDANCE_ERROR')->firstOrFail();
        Storage::disk('local')->assertExists($correction->attachment_path);

        $this->patch(route('employee.requests.update', $correction), [
            'start_date' => '2026-12-15', 'correction_action' => 'CHECK_IN',
            'correction_time_in' => '07:45', 'reason' => 'Bukti diperbarui',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 4096, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $correction->refresh();
        Storage::disk('local')->assertExists($correction->attachment_path);

        $this->post(route('employee.requests.general'), [
            'request_type' => 'KLAIM', 'start_date' => '2026-12-15',
            'reason' => 'Bukti terlalu besar',
            'attachment' => UploadedFile::fake()->create('bukti.pdf', 5121, 'application/pdf'),
        ])->assertSessionHasErrors('attachment');
        $this->assertDatabaseCount('attendance_requests', 2);
    }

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
