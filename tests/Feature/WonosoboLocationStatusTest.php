<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WonosoboLocationStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_wonosobo_branch_accepts_coordinates_inside_its_office_radius(): void
    {
        Office::create([
            'office_code' => '015000',
            'office_name' => 'Kc. Wonosobo',
            'latitude' => -7.3875791,
            'longitude' => 109.9664001,
            'radius_m' => 100,
            'active' => true,
        ]);
        $employee = User::factory()->create([
            'role' => 'employee',
            'branch' => 'Kantor Cabang Wonosobo',
            'office_id' => null,
        ]);

        foreach ([
            [-7.3874917, 109.9663923],
            [-7.3874712, 109.9663716],
        ] as [$latitude, $longitude]) {
            $this->actingAs($employee)->postJson(route('location.status'), compact('latitude', 'longitude'))
                ->assertOk()
                ->assertJsonPath('status', 'within')
                ->assertJsonPath('radius_m', 100)
                ->assertJsonPath('office_name', 'Kc. Wonosobo');
        }

        $this->actingAs($employee)->postJson(route('location.status'), [
            'latitude' => -7.3905791,
            'longitude' => 109.9664001,
        ])->assertOk()->assertJsonPath('status', 'outside');
    }
}
