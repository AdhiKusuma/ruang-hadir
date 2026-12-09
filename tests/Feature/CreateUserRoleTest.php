<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateUserRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_employee_and_admin_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertSee('data-user-role-input', false);
        foreach (['employee', 'admin'] as $role) {
            $id = 'NEW-'.strtoupper($role);
            $this->post(route('admin.users.store'), ['role' => $role, 'employee_id' => $id, 'name' => 'Pengguna Baru', 'pin' => '123456', 'pin_confirmation' => '123456'])->assertSessionHasNoErrors()->assertRedirect();
            $user = User::where('employee_id', $id)->firstOrFail();
            $this->assertSame($role, $user->role);
            $this->assertTrue(Hash::check('123456', $user->password));
            $this->assertTrue($user->active);
        }
        $this->post(route('admin.users.store'), ['role' => 'superadmin', 'employee_id' => 'INVALID', 'name' => 'Invalid', 'pin' => '123456', 'pin_confirmation' => '123456'])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['employee_id' => 'INVALID']);
    }

    public function test_employee_cannot_create_an_admin_account(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($employee)->post(route('admin.users.store'), ['role' => 'admin'])->assertForbidden();
    }
}
