<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceConfirmationSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmation_is_enabled_by_default(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('attendanceConfirmationEnabled', true);
    }

    public function test_admin_can_disable_and_reenable_confirmation_without_changing_verification_rules(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        foreach (['0' => false, '1' => true] as $value => $enabled) {
            $this->actingAs($admin)->put(route('admin.settings.update'), [
                'token_days' => 60,
                'face_match_threshold' => 50,
                'geofence_enabled' => '1',
                'face_recognition_enabled' => '1',
                'attendance_confirmation_enabled' => (string) $value,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($enabled ? 'true' : 'false', Setting::get('attendance_confirmation_enabled'));
            $this->assertSame('true', Setting::get('geofence_enabled'));
            $this->assertSame('true', Setting::get('face_recognition_enabled'));
            $this->actingAs($employee)->get(route('employee.dashboard'))
                ->assertOk()->assertViewHas('attendanceConfirmationEnabled', $enabled)->assertViewHas('faceRequired', true);
        }
    }
}
