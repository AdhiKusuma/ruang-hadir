<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaceRecognitionToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_disable_face_verification_without_disabling_geofenced_attendance(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $office = Office::create([
            'office_name' => 'Kantor Uji',
            'latitude' => -6.975,
            'longitude' => 110.415,
            'radius_m' => 100,
            'active' => true,
        ]);
        $employee = User::factory()->create([
            'role' => 'employee',
            'office_id' => $office->id,
        ]);
        $settings = [
            'geofence_enabled' => '1',
            'default_clock_in' => '07:45',
            'default_clock_out' => '16:00',
            'face_match_threshold' => '50',
            'token_days' => '60',
            'theme_colors' => ['#202022'],
            'sidebar_colors' => ['#FFFFFF'],
            'login_colors' => ['#F5F5F7'],
            'support_contacts' => [],
        ];

        $this->actingAs($admin)->get(route('admin.settings'))
            ->assertOk()->assertSee('Aktifkan verifikasi wajah');
        $this->actingAs($admin)->put(route('admin.settings.update'), $settings)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('false', Setting::get('face_recognition_enabled'));

        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('faceRequired', false);
        $this->actingAs($employee)->post(route('attendance.store'), [
            'action' => 'CHECK_IN',
            'latitude' => $office->latitude,
            'longitude' => $office->longitude,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->employee_id,
            'action' => 'CHECK_IN',
            'face_score' => null,
        ]);

        $this->actingAs($admin)->put(route('admin.settings.update'), $settings + ['face_recognition_enabled' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('true', Setting::get('face_recognition_enabled'));
        $this->actingAs($employee)->post(route('attendance.store'), [
            'action' => 'CHECK_OUT',
            'latitude' => $office->latitude,
            'longitude' => $office->longitude,
        ])->assertSessionHasErrors('attendance');
        $this->assertDatabaseMissing('attendances', [
            'employee_id' => $employee->employee_id,
            'action' => 'CHECK_OUT',
        ]);
    }
}
