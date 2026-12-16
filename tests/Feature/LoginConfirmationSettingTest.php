<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginConfirmationSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_welcome_redirects_employee_login_to_dashboard(): void
    {
        Setting::create(['key' => 'login_confirmation_enabled', 'value' => 'false']);
        $user = User::factory()->create(['role' => 'employee', 'active' => true]);
        $this->post(route('login.store'), ['employee_id' => $user->employee_id, 'pin' => 'password', 'login_type' => 'employee'])
            ->assertRedirectToRoute('employee.dashboard');
        $this->assertAuthenticatedAs($user);
        $this->get(route('login.confirmation'))->assertRedirectToRoute('employee.dashboard');
    }

    public function test_welcome_remains_enabled_by_default(): void
    {
        $user = User::factory()->create(['role' => 'employee', 'active' => true]);
        $this->post(route('login.store'), ['employee_id' => $user->employee_id, 'pin' => 'password', 'login_type' => 'employee'])
            ->assertRedirectToRoute('login.confirmation');
        $this->get(route('login.confirmation'))->assertOk()->assertViewIs('auth.confirmation');
    }

    public function test_disabled_welcome_still_requires_admin_code(): void
    {
        Setting::create(['key' => 'login_confirmation_enabled', 'value' => 'false']);
        $user = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->post(route('login.store'), ['employee_id' => $user->employee_id, 'pin' => 'password', 'login_type' => 'admin'])
            ->assertRedirectToRoute('login.confirmation')->assertSessionHas('admin_2fa_pending', true);
        $this->get(route('login.confirmation'))->assertOk()->assertViewHas('twoFactorPending', true);
        $this->withSession(['admin_2fa_code' => '123456'])->post(route('login.confirmation.verify'), ['otp' => str_split('123456')])
            ->assertRedirectToRoute('admin.dashboard')->assertSessionMissing('admin_2fa_pending');
    }

    public function test_admin_can_save_welcome_preference(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'token_days' => 60, 'face_match_threshold' => 50, 'login_confirmation_enabled' => '0',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('false', Setting::get('login_confirmation_enabled'));
        $this->get(route('admin.settings'))->assertOk()->assertSee('Halaman sambutan setelah login');
    }
}
