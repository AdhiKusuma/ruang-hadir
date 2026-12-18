<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use App\Services\OfficeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SharedHeadOfficeLocationsTest extends TestCase
{
    use RefreshDatabase;

    private function sharedOffices()
    {
        Office::whereIn('office_code', OfficeResolver::SHARED_HEAD_OFFICE_CODES)->delete();

        return collect([
            ['000000', 'Kantor Pusat'], ['001000', 'Kc. Utama'], ['000005', 'Kantor Imam Bonjol'],
        ])->map(fn ($item, $index) => Office::create([
            'office_code' => $item[0], 'office_name' => $item[1], 'latitude' => -7 + $index * .02,
            'longitude' => 110.4, 'radius_m' => 100, 'active' => true,
        ]));
    }

    public function test_each_primary_placement_can_attend_at_all_three_active_points(): void
    {
        $offices = $this->sharedOffices();
        foreach ($offices as $primary) {
            $employee = User::factory()->create(['office_id' => $primary->id, 'branch' => $primary->office_name]);
            $employee->allowedOffices()->attach($primary);
            $this->assertEqualsCanonicalizing($offices->pluck('id')->all(), app(OfficeResolver::class)->allowedFor($employee)->pluck('id')->all());
            $this->actingAs($employee)->get(route('employee.dashboard'))->assertOk()->assertViewHas('officeName', $primary->office_name);
            foreach ($offices as $point) {
                $this->actingAs($employee)->postJson(route('location.status'), [
                    'latitude' => $point->latitude, 'longitude' => $point->longitude,
                ])->assertOk()->assertJsonPath('status', 'within');
            }
        }
    }

    public function test_an_outside_employee_with_one_manual_visit_point_does_not_get_all_shared_points(): void
    {
        $offices = $this->sharedOffices();
        $outside = Office::create(['office_code' => '999000', 'office_name' => 'Kc. Lain', 'active' => true, 'latitude' => -8, 'longitude' => 111]);
        $employee = User::factory()->create(['office_id' => $outside->id, 'branch' => 'Kantor Pusat']);
        $employee->allowedOffices()->attach($offices->first());
        $this->assertSame([$offices->first()->id], app(OfficeResolver::class)->allowedFor($employee)->pluck('id')->all());
    }

    public function test_inactive_and_unmapped_shared_points_are_excluded_and_legacy_placement_is_supported(): void
    {
        $offices = $this->sharedOffices();
        $offices[1]->update(['active' => false]);
        $offices[2]->update(['latitude' => null]);
        $employee = User::factory()->create(['office_id' => null, 'branch' => 'Kantor Cabang Utama']);
        $this->assertSame([$offices[0]->id], app(OfficeResolver::class)->allowedFor($employee)->pluck('id')->all());
    }
}
