<?php

namespace Tests\Feature;

use App\Models\FaceProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeleteFaceProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_delete_only_the_selected_face_with_confirmation(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        $other = User::factory()->create(['role' => 'employee']);
        $profile = FaceProfile::create(['user_id' => $employee->id, 'embedding' => [0.1], 'model_version' => 'test', 'reference_photo_path' => 'faces/test.enc', 'consent_at' => now(), 'enrolled_at' => now()]);
        $otherProfile = FaceProfile::create(['user_id' => $other->id, 'embedding' => [0.2], 'model_version' => 'test', 'consent_at' => now(), 'enrolled_at' => now()]);
        Storage::disk('local')->put('faces/test.enc', 'encrypted');
        $url = route('admin.employees.face.delete', $employee);
        $this->actingAs($admin)->delete($url)->assertSessionHasErrors('confirm_delete_face');
        $this->assertModelExists($profile);
        $this->delete($url, ['confirm_delete_face' => '1'])->assertRedirect()->assertSessionHas('success');
        $this->assertModelMissing($profile);
        $this->assertModelExists($employee);
        $this->assertModelExists($otherProfile);
        Storage::disk('local')->assertMissing('faces/test.enc');
        $this->assertDatabaseHas('audit_logs', ['route_name' => 'admin.employees.face.delete']);
    }

    public function test_employee_cannot_delete_face_profiles(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($employee)->delete(route('admin.employees.face.delete', $employee), ['confirm_delete_face' => '1'])->assertForbidden();
    }
}
