<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrimaryOfficeDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_primary_office_is_explicit_even_when_multiple_locations_share_a_branch(): void
    {
        $legacy = Office::create([
            'office_name' => 'Kantor Cabang Utama',
            'branch_name' => 'Kantor Pusat',
            'latitude' => -6.975163,
            'longitude' => 110.415805,
            'radius_m' => 100,
            'active' => true,
        ]);
        $central = Office::create([
            'office_code' => '000000',
            'office_name' => 'Kantor Pusat',
            'latitude' => -6.9752363,
            'longitude' => 110.4158259,
            'radius_m' => 99,
            'active' => true,
        ]);
        $bonjol = Office::create([
            'office_code' => '000005',
            'office_name' => 'Kantor Imam Bonjol',
            'latitude' => -6.9765283,
            'longitude' => 110.4124368,
            'radius_m' => 100,
            'active' => true,
        ]);
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Pusat',
            'office_id' => $legacy->id,
        ]);
        $employee->allowedOffices()->sync([$legacy->id, $central->id, $bonjol->id]);

        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('officeName', 'Kantor Cabang Utama');

        foreach ([$legacy, $central, $bonjol] as $office) {
            $this->actingAs($employee)->postJson(route('location.status'), [
                'latitude' => $office->latitude,
                'longitude' => $office->longitude,
            ])->assertOk()->assertJsonPath('status', 'within');
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.assignments'))
            ->assertOk()->assertSee('name="primary_office_id"', false);
        $this->actingAs($admin)->get(route('admin.employees'))
            ->assertOk()->assertSee('name="primary_office_id"', false);
        $this->actingAs($admin)->post(route('admin.assignments.office'), [
            'employee_id' => $employee->employee_id,
            'office_ids' => [$legacy->id, $central->id, $bonjol->id],
            'primary_office_id' => $central->id,
        ])->assertRedirect(route('admin.assignments'));

        $this->assertSame($central->id, $employee->fresh()->office_id);
        $this->assertDatabaseCount('employee_office_accesses', 3);
        $employee->refresh();
        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('officeName', 'Kantor Pusat');

        $this->actingAs($admin)->post(route('admin.assignments.office'), [
            'employee_id' => $employee->employee_id,
            'office_ids' => [$legacy->id, $central->id, $bonjol->id],
            'primary_office_id' => $legacy->id,
        ])->assertRedirect(route('admin.assignments'));

        $this->assertSame($legacy->id, $employee->fresh()->office_id);
        $employee->refresh();
        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertOk()->assertViewHas('officeName', 'Kantor Cabang Utama');

        $this->actingAs($admin)->post(route('admin.assignments.office'), [
            'employee_id' => $employee->employee_id,
            'office_ids' => [$legacy->id, $central->id],
            'primary_office_id' => $bonjol->id,
        ])->assertSessionHasErrors('primary_office_id');
    }
}
