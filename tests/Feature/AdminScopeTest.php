<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_scoped_admin_sees_assigned_branch_and_its_cash_offices_only(): void
    {
        $branch = Office::create([
            'office_code' => '999000', 'office_type' => 'Kantor cabang',
            'office_name' => 'Kc. Cakupan', 'active' => true,
        ]);
        $cash = Office::create([
            'office_code' => '999001', 'branch_code' => '999000', 'branch_name' => 'KC. Cakupan',
            'office_type' => 'Kantor kas', 'office_name' => 'KanKas Turunan', 'active' => true,
        ]);
        $other = Office::create([
            'office_code' => '998000', 'office_type' => 'Kantor cabang',
            'office_name' => 'KC. Lain', 'active' => true,
        ]);

        $admin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $admin->adminOffices()->attach($branch);

        $inside = User::factory()->create(['role' => 'employee', 'office_id' => $branch->id, 'active' => true]);
        $cashEmployee = User::factory()->create(['role' => 'employee', 'office_id' => $cash->id, 'active' => true]);
        $outside = User::factory()->create(['role' => 'employee', 'office_id' => $other->id, 'active' => true]);
        $legacy = User::factory()->create(['role' => 'employee', 'office_id' => null, 'branch' => 'Kantor Cabang Cakupan', 'active' => true]);
        $legacyCash = User::factory()->create(['role' => 'employee', 'office_id' => null, 'branch' => 'Kantor Kas Turunan', 'active' => true]);

        AttendanceRequest::create([
            'request_id' => 'REQ-SCOPE-IN', 'submitted_at' => now(), 'attendance_date' => '2026-12-15',
            'employee_id' => $inside->employee_id, 'employee_name' => $inside->name,
            'request_type' => 'SAKIT', 'status' => 'PENDING', 'reason' => 'Tes cakupan',
        ]);
        AttendanceRequest::create([
            'request_id' => 'REQ-SCOPE-OUT', 'submitted_at' => now(), 'attendance_date' => '2026-12-15',
            'employee_id' => $outside->employee_id, 'employee_name' => $outside->name,
            'request_type' => 'SAKIT', 'status' => 'PENDING', 'reason' => 'Tes cakupan',
        ]);
        AttendanceRequest::create([
            'request_id' => 'REQ-SCOPE-LEGACY', 'submitted_at' => now(), 'attendance_date' => '2026-12-15',
            'employee_id' => $legacy->employee_id, 'employee_name' => $legacy->name,
            'request_type' => 'SAKIT', 'status' => 'PENDING', 'reason' => 'Tes label cabang lama',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.employees', ['date' => '2026-12-15']))
            ->assertOk()
            ->assertDontSee('name="branch"', false)
            ->assertViewHas('employeeRows', function ($rows) use ($inside, $cashEmployee, $legacy, $legacyCash, $outside): bool {
                $ids = collect($rows->items())->pluck('user.employee_id')->all();

                return in_array($inside->employee_id, $ids, true)
                    && in_array($cashEmployee->employee_id, $ids, true)
                    && in_array($legacy->employee_id, $ids, true)
                    && in_array($legacyCash->employee_id, $ids, true)
                    && ! in_array($outside->employee_id, $ids, true);
            })
            ->assertViewHas('directoryOfficeGroups', fn ($groups): bool => $groups->flatMap(fn ($group) => $group['offices'])->pluck('id')->sort()->values()->all()
                === collect([$branch->id, $cash->id])->sort()->values()->all());

        $this->get(route('admin.attendance', ['from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk()
            ->assertViewHas('officeTypeOptions', fn ($types): bool => $types->all() === ['Kantor cabang', 'Kantor kas'])
            ->assertViewHas('officeGroups', fn ($groups): bool => $groups->flatMap(fn ($group) => $group['offices'])->pluck('id')->sort()->values()->all()
                === collect([$branch->id, $cash->id])->sort()->values()->all());

        $this->get(route('admin.approvals'))
            ->assertOk()
            ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 2
                && $requests->pluck('employee_id')->contains($inside->employee_id)
                && $requests->pluck('employee_id')->contains($legacy->employee_id))
            ->assertViewHas('approvalOfficeGroups', fn ($groups): bool => $groups->flatMap(fn ($group) => $group['offices'])->pluck('id')->sort()->values()->all()
                === collect([$branch->id, $cash->id])->sort()->values()->all());

        $this->get(route('admin.approvals', ['approval_office' => $branch->id]))
            ->assertOk()
            ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 2);

        $this->get(route('admin.approvals', ['approval_office' => $other->id]))
            ->assertOk()
            ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 0);

        $this->get(route('admin.assignments'))
            ->assertOk()
            ->assertViewHas('offices', fn ($offices): bool => ! $offices->pluck('id')->contains($other->id));
    }

    public function test_scoped_admin_cannot_open_global_administration_pages(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);

        $this->actingAs($admin)->get(route('admin.users'))->assertForbidden();
        $this->get(route('admin.imports.create'))->assertForbidden();
        $this->get(route('admin.offices'))->assertForbidden();
    }

    public function test_cash_office_assignment_does_not_grant_every_employee_in_parent_branch(): void
    {
        $cash = Office::create([
            'office_code' => '010001', 'branch_code' => '010000',
            'branch_name' => 'Kc. Cakupan', 'office_type' => 'Kantor kas',
            'office_name' => 'KanKas Turunan', 'active' => true,
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $admin->adminOffices()->attach($cash);
        $legacy = User::factory()->create([
            'role' => 'employee', 'office_id' => null,
            'branch' => 'Kantor Cabang Cakupan', 'active' => true,
        ]);

        $this->assertFalse(app(\App\Services\AdminScopeService::class)->allowsEmployee($admin, $legacy));
    }

    public function test_branch_and_cash_filters_include_legacy_cash_employee(): void
    {
        $branch = Office::where('office_code', '002000')->firstOrFail();
        $cash = Office::where('office_code', '002002')->firstOrFail();
        $admin = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $admin->adminOffices()->attach($branch);
        $employee = User::factory()->create([
            'role' => 'employee', 'office_id' => null,
            'branch' => 'Kantor Kas Sumber', 'active' => true,
        ]);

        $this->actingAs($admin)->get(route('admin.employees', [
            'date' => '2026-12-15', 'branch' => $branch->office_name, 'office_id' => $cash->id,
        ]))->assertOk()->assertViewHas('employeeRows', fn ($rows): bool => $rows->total() === 1
            && $rows->first()['user']->id === $employee->id);
    }
}
