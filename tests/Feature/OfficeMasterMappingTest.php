<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficeMasterMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_master_sync_is_repeatable_and_preserves_existing_geofences(): void
    {
        $office = Office::query()->where('office_code', '002002')->firstOrFail();
        $office->update(['office_type' => 'Lama', 'branch_code' => 'lama', 'branch_name' => 'Lama', 'latitude' => -6.1234567, 'radius_m' => 375]);
        $before = Office::query()->count();

        $this->artisan('offices:sync-master --apply')->assertSuccessful();
        $office->refresh();
        $this->assertSame('Kantor kas', $office->office_type);
        $this->assertSame('002000', $office->branch_code);
        $this->assertSame('Kc. Rembang', $office->branch_name);
        $this->assertEquals(-6.1234567, $office->latitude);
        $this->assertSame(375, $office->radius_m);
        $this->assertSame($before + 1, Office::query()->count());
        $this->assertSame(1, Office::query()->where('office_code', '010007')->count());

        $this->artisan('offices:sync-master --apply')->assertSuccessful();
        $this->assertSame($before + 1, Office::query()->count());
    }

    public function test_report_filters_by_parent_and_type_with_same_selection_as_export(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $branch = Office::query()->where('office_code', '002000')->firstOrFail();
        $cash = Office::query()->where('office_code', '002002')->firstOrFail();
        $other = Office::query()->where('office_code', '003000')->firstOrFail();
        User::factory()->create(['role' => 'employee', 'active' => true, 'office_id' => $cash->id]);
        User::factory()->create(['role' => 'employee', 'active' => true, 'office_id' => $other->id]);

        $query = ['from' => '2026-12-07', 'to' => '2026-12-07', 'branch_office_id' => $branch->id, 'office_type' => 'Kantor kas'];
        $this->actingAs($admin)->get(route('admin.attendance', $query))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary) => $summary['rows'] === 1)
            ->assertSee('name="branch_office_id"', false);
        $this->get(route('admin.attendance.export', $query))->assertOk();

        $book = app(\App\Services\AttendanceExportService::class)->build(collect(), [
            'from' => \Carbon\Carbon::parse('2026-12-07'),
            'to' => \Carbon\Carbon::parse('2026-12-07'),
            'search' => '',
            'office_id' => '',
            'branch_office_id' => (string) $branch->id,
            'office_type' => 'Kantor kas',
            'status' => '',
        ]);
        $scope = $book->getActiveSheet()->getCell('A4')->getValue();
        $this->assertStringContainsString('Cabang: '.$branch->display_name, $scope);
        $this->assertStringContainsString('Jenis: Kantor kas', $scope);
        $book->disconnectWorksheets();
    }

    public function test_office_directory_groups_cash_offices_under_selected_branch(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->artisan('offices:sync-master --apply')->assertSuccessful();

        $this->actingAs($admin)->get(route('admin.offices', ['branch' => '002000', 'type' => 'Kantor kas']))
            ->assertOk()
            ->assertViewHas('officeGroups', function ($groups) {
                return $groups->count() === 1
                    && $groups->first()['parent']->office_code === '002000'
                    && $groups->first()['children']->pluck('office_code')->contains('002002');
            })
            ->assertSee('KanKas Sumber');
    }

    public function test_attendance_office_picker_groups_canonical_offices_by_branch(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->artisan('offices:sync-master --apply')->assertSuccessful();
        $legacy = Office::query()->create(['office_name' => 'KanKas Sumber', 'active' => true]);
        $branch = Office::query()->where('office_code', '002000')->firstOrFail();
        $cash = Office::query()->where('office_code', '002002')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.attendance', ['from' => '2026-12-08', 'to' => '2026-12-08']))
            ->assertOk()
            ->assertSee('<optgroup label="'.$branch->display_name.'">', false)
            ->assertSee('data-report-office data-searchable', false)
            ->assertSee('value="'.$cash->id.'" data-branch-id="'.$branch->id.'" data-office-type="Kantor kas"', false)
            ->assertDontSee('value="'.$legacy->id.'" data-branch-id=', false)
            ->assertSee('attendance-report-filters.js');
    }

    public function test_master_sync_reuses_uncoded_tawangmangu_and_keeps_employee_assignment(): void
    {
        $legacy = Office::query()->create([
            'office_name' => 'KanKas Tawangmangu',
            'latitude' => -7.668821,
            'longitude' => 111.119423,
            'radius_m' => 125,
            'active' => true,
        ]);
        $employee = User::factory()->create(['role' => 'employee', 'office_id' => $legacy->id]);
        $count = Office::query()->count();

        $this->artisan('offices:sync-master --apply')->assertSuccessful();

        $this->assertSame($count, Office::query()->count());
        $this->assertSame('010007', $legacy->fresh()->office_code);
        $this->assertSame('010000', $legacy->fresh()->branch_code);
        $this->assertSame(125, $legacy->fresh()->radius_m);
        $this->assertSame($legacy->id, $employee->fresh()->office_id);
    }

    public function test_directory_hides_legacy_duplicates_without_removing_employee_locations(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $legacy = Office::query()->create(['office_name' => 'KC Rembang', 'active' => true, 'latitude' => -6.7, 'longitude' => 111.3]);
        $employee = User::factory()->create(['role' => 'employee', 'office_id' => $legacy->id]);
        $this->artisan('offices:sync-master --apply')->assertSuccessful();

        $this->actingAs($admin)->get(route('admin.offices', ['search' => 'Rembang']))
            ->assertOk()
            ->assertViewHas('offices', fn ($offices) => $offices->every(fn (Office $office) => filled($office->office_code)))
            ->assertViewHas('officeGroups', fn ($groups) => $groups->count() === 1 && $groups->first()['parent']->office_code === '002000')
            ->assertDontSee('Lokasi tambahan');
        $this->assertSame($legacy->id, $employee->fresh()->office_id);
        $this->assertDatabaseHas('offices', ['id' => $legacy->id]);
    }
}
