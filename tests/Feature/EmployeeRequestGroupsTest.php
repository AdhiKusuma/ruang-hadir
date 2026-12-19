<?php

namespace Tests\Feature;

use App\Models\AttendanceRequest;
use App\Models\User;
use App\Services\EmployeeRequestGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeRequestGroupsTest extends TestCase
{
    use RefreshDatabase;

    private function row(User $user, string $day, array $values = []): AttendanceRequest
    {
        return AttendanceRequest::create(array_merge([
            'request_id' => (string) str()->uuid(), 'submitted_at' => '2026-12-18 15:00:00',
            'attendance_date' => $day, 'employee_id' => $user->employee_id, 'employee_name' => $user->name,
            'request_type' => 'ATTENDANCE_ERROR', 'status' => 'PENDING',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:30', 'reason' => 'pengajuan',
        ], $values));
    }

    public function test_existing_daily_range_is_displayed_as_one_collapsible_group_with_individual_edits(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        foreach (range(21, 26) as $day) $this->row($user, '2026-11-'.$day);
        $this->actingAs($user)->get(route('employee.dashboard'))->assertOk()
            ->assertViewHas('requestGroups', fn ($groups) => $groups->count() === 1 && $groups->first()->count() === 6)
            ->assertSee('6 tanggal')->assertSee('Lihat rincian')->assertSee('request-range-group', false)
            ->assertSee('data-edit-request=', false);
        $this->assertDatabaseCount('attendance_requests', 6);
    }

    public function test_new_batch_stays_grouped_after_individual_review_without_including_another_submission(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user)->post(route('employee.requests.correction'), [
            'attendance_date' => '2026-11-21', 'end_date' => '2026-11-25',
            'correction_action' => 'CHECK_IN', 'correction_time_in' => '07:30', 'reason' => 'pengajuan',
        ])->assertSessionHasNoErrors();
        AttendanceRequest::first()->update(['status' => 'APPROVED']);
        $this->row($user, '2026-11-26');
        $this->row($other, '2026-11-27');
        $this->actingAs($user)->get(route('employee.dashboard'))->assertOk()
            ->assertViewHas('requestGroups', fn ($groups) => $groups->count() === 2 && $groups->contains(fn ($group) => $group->count() === 4))
            ->assertSee('Ditinjau sebagian');
        $this->assertDatabaseCount('attendance_requests', 6);
    }

    public function test_legacy_rows_with_different_actions_or_non_contiguous_dates_are_not_combined(): void
    {
        $user = User::factory()->create();
        $a = $this->row($user, '2026-11-21');
        $b = $this->row($user, '2026-11-23');
        $c = $this->row($user, '2026-11-22', ['correction_action' => 'CHECK_OUT', 'correction_time_out' => '16:00']);
        $groups = app(EmployeeRequestGroups::class)->group(collect([$a, $b, $c]));
        $this->assertSame(3, $groups->count());
    }
    public function test_admin_list_groups_a_whole_range_before_pagination_and_keeps_daily_review_links(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18));
        $user = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $batch = (string) str()->uuid();
        foreach (range(1, 12) as $day) {
            $date = '2026-11-'.str_pad($day, 2, '0', STR_PAD_LEFT);
            $this->row($user, $date, ['request_id' => 'CORR-'.$batch.'-'.$date]);
        }
        $this->row($user, '2026-11-20', ['reason' => 'Pengajuan terpisah']);
        $this->actingAs($admin)->get(route('admin.approvals'))->assertOk()
            ->assertViewHas('approvalGroups', fn ($groups) => $groups->total() === 2 && $groups->getCollection()->contains(fn ($g) => $g->count() === 12))
            ->assertViewHas('requests', fn ($requests) => $requests->total() === 13 && $requests->count() === 13)
            ->assertSee('12 tanggal')->assertSee('admin-approval-range', false);
        $selected = AttendanceRequest::where('attendance_date', '2026-11-06')->firstOrFail();
        $this->get(route('admin.approvals', ['approval_selected' => $selected->id]))->assertOk()
            ->assertViewHas('approvalSelected', fn ($request) => $request->id === $selected->id)
            ->assertSee(route('admin.requests.approve', $selected), false);
        $this->get(route('admin.approvals', ['approval_from' => '2026-11-04', 'approval_to' => '2026-11-06']))
            ->assertOk()->assertViewHas('approvalGroups', fn ($groups) => $groups->total() === 1 && $groups->first()->count() === 3);
        $this->assertDatabaseCount('attendances', 0);
        $this->assertSame(13, AttendanceRequest::where('status', 'PENDING')->count());
    }

}
