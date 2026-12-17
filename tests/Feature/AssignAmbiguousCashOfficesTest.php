<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use App\Services\OfficeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignAmbiguousCashOfficesTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_uses_existing_coded_office_without_overwriting_custom_placement(): void
    {
        $employee = User::factory()->create([
            'employee_id' => '117-047',
            'role' => 'employee',
            'branch' => 'Kantor Kas Sidoharjo',
            'office_id' => null,
        ]);
        $custom = User::factory()->create([
            'employee_id' => '118-006',
            'role' => 'employee',
            'branch' => 'Kantor Kas Sidoharjo',
            'office_id' => Office::query()->where('office_code', '007002')->firstOrFail()->id,
        ]);
        $confirmed = User::factory()->create([
            'employee_id' => '118-095',
            'role' => 'employee',
            'branch' => 'Kantor Kas Sidoharjo',
            'office_id' => null,
        ]);
        $bulu = User::factory()->create([
            'employee_id' => '121-050',
            'role' => 'employee',
            'branch' => 'Kantor Kas Bulu',
            'office_id' => null,
        ]);

        $this->artisan('offices:assign-legacy-cash')->assertExitCode(0);
        $this->assertNull($employee->fresh()->office_id);

        $this->artisan('offices:assign-legacy-cash --apply')->assertExitCode(0);
        $this->assertSame(
            Office::query()->where('office_code', '007002')->firstOrFail()->id,
            $employee->fresh()->office_id,
        );
        $this->assertEqualsCanonicalizing(
            Office::query()->whereIn('office_code', ['007002', '007000'])->pluck('id')->all(),
            app(OfficeResolver::class)->allowedFor($employee->fresh())->pluck('id')->all(),
        );
        $this->assertSame($custom->office_id, $custom->fresh()->office_id);
        $this->assertSame(
            Office::query()->where('office_code', '008006')->firstOrFail()->id,
            $confirmed->fresh()->office_id,
        );
        $this->assertSame(
            Office::query()->where('office_code', '011003')->firstOrFail()->id,
            $bulu->fresh()->office_id,
        );
    }
}
