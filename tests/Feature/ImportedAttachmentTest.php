<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportedAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_imported_drive_link_can_be_previewed_and_opened(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $url = 'https://drive.google.com/file/d/example_id/view?usp=drivesdk';
        $row = AttendanceRequest::create(['request_id' => 'ATTACHMENT-TEST', 'employee_id' => 'EMP', 'employee_name' => 'Test', 'attendance_date' => '2026-12-10', 'submitted_at' => now(), 'request_type' => 'SAKIT', 'status' => 'PENDING', 'attachment_path' => $url]);
        $endpoint = route('admin.requests.attachment', $row);
        $this->actingAs($admin)->get($endpoint.'?preview=1')->assertOk()->assertJson(['external_url' => $url]);
        $this->get($endpoint)->assertRedirect($url);
        Storage::fake('local');
        Storage::disk('local')->put('attendance-requests/test.pdf', '%PDF-1.4 test');
        $row->update(['attachment_path' => 'attendance-requests/test.pdf']);
        $this->get($endpoint.'?preview=1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $row->update(['attachment_path' => 'javascript:alert(1)']);
        $this->get($endpoint)->assertNotFound();
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($employee)->get($endpoint.'?preview=1')->assertForbidden();
    }
}
