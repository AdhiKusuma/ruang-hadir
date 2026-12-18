<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Office;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\OfficeResolver;
use App\Services\SimpegOfficeAssignments;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SimpegOfficeSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 18));
        config(['database.connections.simpeg' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('simpeg');
        Schema::connection('simpeg')->create('tb_jabatan', function (Blueprint $table) {
            $table->increments('id_jab');
            $table->string('id_peg');
            $table->string('unit_kerja')->nullable();
            $table->string('status_jab');
            $table->string('tmt_jabatan')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('simpeg');
        parent::tearDown();
    }

    private function position(string $id, string $code, ?string $date = '2026-12-01', string $status = 'Aktif'): void
    {
        DB::connection('simpeg')->table('tb_jabatan')->insert([
            'id_peg' => $id, 'unit_kerja' => $code, 'tmt_jabatan' => $date, 'status_jab' => $status,
        ]);
    }

    private function office(string $code, string $type = 'Kantor cabang', ?string $parent = null): Office
    {
        return Office::create([
            'office_code' => $code, 'office_name' => 'Kantor '.$code, 'office_type' => $type,
            'branch_code' => $parent ?? $code, 'branch_name' => 'Cabang '.($parent ?? $code),
            'latitude' => -7.5, 'longitude' => 110.5, 'radius_m' => 100, 'active' => true,
        ]);
    }

    public function test_effective_latest_assignment_preserves_leading_zeroes_and_rejects_conflicts(): void
    {
        $this->position('A', '007000', '2026-01-01');
        $this->position('A', '008006', '2026-12-18');
        $this->position('A', '009000', '2026-12-19');
        $this->position('A', '010000', '2026-12-18', 'Non');
        $this->position('B', '007000');
        $this->position('B', '008000');
        $this->position('C', '009000', '2026-12-19');
        $this->position('D', '007000', null, ' Atif ');
        $this->position('E', '007000', '2026-02-30');
        $result = app(SimpegOfficeAssignments::class)->read();
        $this->assertSame(['A' => '008006', 'D' => '007000'], $result['assignments']);
        $this->assertArrayHasKey('B', $result['issues']);
        $this->assertArrayHasKey('C', $result['issues']);
        $this->assertArrayHasKey('E', $result['issues']);
    }

    public function test_preview_then_apply_moves_access_to_new_cash_office_and_parent_without_rewriting_history(): void
    {
        $old = $this->office('997000');
        $parent = $this->office('998000');
        $cash = $this->office('998001', 'Kantor kas', '998000');
        $employee = User::factory()->create(['employee_id' => 'SYNC-1', 'office_id' => $old->id, 'branch' => $old->branch_name]);
        $employee->allowedOffices()->sync([$old->id => ['simpeg_managed' => true]]);
        $attendance = Attendance::create([
            'attendance_date' => '2026-12-01', 'logged_at' => '2026-12-01 07:30:00',
            'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'action' => 'CHECK_IN', 'office_id' => $old->id, 'source' => 'browser-geolocation',
        ]);
        $before = $attendance->fresh()->getAttributes();
        $this->position('SYNC-1', '998001');
        $sourceRows = DB::connection('simpeg')->table('tb_jabatan')->get()->toArray();

        $this->artisan('simpeg:sync-offices')->assertSuccessful();
        $this->assertSame($old->id, $employee->fresh()->office_id);
        $this->assertSame(0, AuditLog::count());
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertSame($cash->id, $employee->fresh()->office_id);
        $this->assertSame($cash->branch_name, $employee->fresh()->branch);
        $this->assertEqualsCanonicalizing([$cash->id, $parent->id], $employee->fresh()->allowedOffices->modelKeys());
        $this->assertEqualsCanonicalizing([$cash->id, $parent->id], app(OfficeResolver::class)->allowedFor($employee->fresh())->modelKeys());
        $this->assertSame($before, $attendance->fresh()->getAttributes());
        $this->assertEquals($sourceRows, DB::connection('simpeg')->table('tb_jabatan')->get()->toArray());
        $this->assertSame(1, AuditLog::where('action', 'simpeg.office.synced')->count());
        $oldAdmin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $oldAdmin->adminOffices()->attach($old);
        $newAdmin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $newAdmin->adminOffices()->attach($parent);
        $scope = app(AdminScopeService::class);
        $this->assertFalse($scope->allowsEmployee($oldAdmin, $employee->fresh()));
        $this->assertTrue($scope->allowsEmployee($newAdmin, $employee->fresh()));
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertSame(1, AuditLog::count());
    }

    public function test_same_primary_office_preserves_custom_access_and_admin_accounts(): void
    {
        $office = $this->office('998000');
        $extra = $this->office('997000');
        $employee = User::factory()->create(['employee_id' => 'SYNC-1', 'office_id' => $office->id, 'branch' => $office->branch_name]);
        $employee->allowedOffices()->sync([$office->id, $extra->id]);
        $admin = User::factory()->create(['employee_id' => 'ADMIN-SYNC', 'role' => 'admin', 'office_id' => $extra->id]);
        $this->position('SYNC-1', '998000');
        $this->position('ADMIN-SYNC', '998000');
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$office->id, $extra->id], $employee->fresh()->allowedOffices->modelKeys());
        $this->assertSame($extra->id, $admin->fresh()->office_id);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_transfer_preserves_manual_locations_but_replaces_automatic_locations(): void
    {
        $old = $this->office('997000');
        $manual = $this->office('996000');
        $target = $this->office('998000');
        $next = $this->office('999000');
        $employee = User::factory()->create(['employee_id' => 'MULTI', 'office_id' => $old->id]);
        $employee->allowedOffices()->sync([
            $old->id => ['simpeg_managed' => true], $manual->id => ['simpeg_managed' => false],
        ]);
        $this->position('MULTI', $target->office_code);
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$manual->id, $target->id], $employee->fresh()->allowedOffices->modelKeys());
        $this->assertFalse((bool) $employee->fresh()->allowedOffices->find($manual->id)->pivot->simpeg_managed);
        $this->assertTrue((bool) $employee->fresh()->allowedOffices->find($target->id)->pivot->simpeg_managed);
        $this->position('MULTI', $next->office_code, '2026-12-18');
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$manual->id, $next->id], $employee->fresh()->allowedOffices->modelKeys());
    }

    public function test_sync_adds_all_three_shared_points_even_without_a_primary_office_change(): void
    {
        Office::whereIn('office_code', OfficeResolver::SHARED_HEAD_OFFICE_CODES)->delete();
        $offices = collect(OfficeResolver::SHARED_HEAD_OFFICE_CODES)->map(fn ($code) => $this->office($code));
        foreach ($offices as $index => $primary) {
            $employee = User::factory()->create(['employee_id' => 'SHARED-'.$index, 'office_id' => $primary->id, 'branch' => $primary->branch_name]);
            $employee->allowedOffices()->attach($primary);
            $this->position($employee->employee_id, $primary->office_code);
        }
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        foreach ($offices as $index => $primary) {
            $employee = User::where('employee_id', 'SHARED-'.$index)->firstOrFail();
            $this->assertSame($primary->id, $employee->office_id);
            $this->assertEqualsCanonicalizing($offices->pluck('id')->all(), $employee->allowedOffices->modelKeys());
        }
        $auditCount = AuditLog::count();
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertSame($auditCount, AuditLog::count());
    }

    public function test_legacy_audit_can_restore_three_manual_locations_and_will_not_overwrite_later_choices(): void
    {
        $offices = collect(['996000', '997000', '998000'])->map(fn ($code) => $this->office($code));
        $primary = $offices->last();
        $employee = User::factory()->create(['employee_id' => 'MULTI', 'office_id' => $primary->id]);
        $employee->allowedOffices()->sync([$primary->id]);
        AuditLog::create([
            'action' => 'simpeg.office.synced', 'auditable_type' => User::class, 'auditable_id' => $employee->id,
            'description' => 'Legacy sync', 'metadata' => [
                'before' => ['office_ids' => $offices->pluck('id')->all()],
                'after' => ['office_id' => $primary->id, 'office_ids' => [$primary->id]],
            ],
        ]);
        $this->artisan('simpeg:restore-manual-locations --employee=MULTI')->assertSuccessful();
        $this->assertSame([$primary->id], $employee->fresh()->allowedOffices->modelKeys());
        $this->artisan('simpeg:restore-manual-locations --employee=MULTI --apply')->assertSuccessful();
        $this->assertEqualsCanonicalizing($offices->pluck('id')->all(), $employee->fresh()->allowedOffices->modelKeys());
        $this->assertSame(0, $employee->allowedOffices()->wherePivot('simpeg_managed', true)->count());
        $this->artisan('simpeg:restore-manual-locations --employee=MULTI --apply')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('action', 'simpeg.locations.restored')->count());
        // An administrator's later, different set must not be replaced from an old audit.
        $employee->allowedOffices()->sync([$primary->id, $offices->first()->id]);
        $this->artisan('simpeg:restore-manual-locations --employee=MULTI --apply')->assertSuccessful();
        $this->assertSame(2, $employee->allowedOffices()->count());
    }

    public function test_invalid_targets_and_ambiguous_positions_keep_current_assignment(): void
    {
        $old = $this->office('997000');
        $inactive = $this->office('998000');
        $inactive->update(['active' => false]);
        $cash = $this->office('999001', 'Kantor kas', '999000');
        foreach (['MISSING', 'INACTIVE', 'AMBIGUOUS', 'PARENT', 'NO-SOURCE'] as $id) {
            User::factory()->create(['employee_id' => $id, 'office_id' => $old->id]);
        }
        $this->position('MISSING', '999999');
        $this->position('INACTIVE', '998000');
        $this->position('AMBIGUOUS', '998000');
        $this->position('AMBIGUOUS', '997000');
        $this->position('PARENT', $cash->office_code);
        $this->artisan('simpeg:sync-offices --apply')->assertSuccessful();
        $this->assertSame(5, User::where('office_id', $old->id)->count());
        $this->assertSame(0, AuditLog::count());
    }

    public function test_employee_option_only_changes_requested_employee_and_connection_failure_does_not_write(): void
    {
        $office = $this->office('998000');
        foreach (['SYNC-1', 'SYNC-2'] as $id) {
            User::factory()->create(['employee_id' => $id, 'office_id' => null]);
            $this->position($id, '998000');
        }
        $this->artisan('simpeg:sync-offices --apply --employee=SYNC-1')->assertSuccessful();
        $this->assertSame($office->id, User::where('employee_id', 'SYNC-1')->first()->office_id);
        $this->assertNull(User::where('employee_id', 'SYNC-2')->first()->office_id);
        config(['database.connections.simpeg.database' => null]);
        $this->artisan('simpeg:sync-offices --apply')->assertFailed();
        $this->assertNull(User::where('employee_id', 'SYNC-2')->first()->office_id);
        $this->assertSame(1, AuditLog::count());
    }
}
