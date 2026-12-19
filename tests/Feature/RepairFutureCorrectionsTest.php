<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\User;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class RepairFutureCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'attendance:repair-future-corrections';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        Storage::fake('local');
    }

    private function fixture(string $date = '2026-12-25', ?User $employee = null): array
    {
        $employee ??= User::factory()->create(['role' => 'employee']);
        $request = AttendanceRequest::create(['request_id' => (string) str()->uuid(),
            'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'request_type' => 'ATTENDANCE_ERROR', 'status' => 'APPROVED', 'submitted_at' => now(),
            'attendance_date' => $date, 'correction_action' => 'BOTH', 'reason' => 'Koreksi lama',
            'admin_note' => 'Catatan admin asli']);
        foreach (['CHECK_IN' => '07:45', 'CHECK_OUT' => '16:00'] as $action => $time) {
            Attendance::create(['employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                'attendance_date' => $date, 'logged_at' => $date.' '.$time, 'action' => $action,
                'source' => 'attendance-error-approved', 'note' => 'Koreksi lama']);
        }
        app(AttendanceFactService::class)->refreshEmployeeDate($employee->employee_id, $date);

        return [$employee, $request];
    }

    private function commandOptions(bool $apply = false): array
    {
        return ['--from' => '2026-12-20', '--to' => '2026-12-31', '--apply' => $apply];
    }

    public function test_preview_is_read_only(): void
    {
        [$employee, $request] = $this->fixture();
        $before = $request->fresh()->getAttributes();
        $this->artisan(self::COMMAND, $this->commandOptions())->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_apply_repairs_all_employees_across_dates_but_preserves_other_sources_today_and_history(): void
    {
        [$first, $firstRequest] = $this->fixture();
        $guard = User::factory()->create(['role' => 'employee', 'department' => 'Satpam']);
        [$second, $secondRequest] = $this->fixture('2026-12-30', $guard);
        $this->fixture('2026-12-18', $first);
        $this->fixture('2026-12-19', $first);
        $import = Attendance::create(['employee_id' => $first->employee_id, 'employee_name' => $first->name,
            'attendance_date' => '2026-12-31', 'logged_at' => '2026-12-31 07:45',
            'action' => 'CHECK_IN', 'source' => 'spreadsheet-import']);
        $this->artisan(self::COMMAND, $this->commandOptions(true))->assertExitCode(0);
        $this->assertDatabaseMissing('attendances', ['employee_id' => $first->employee_id, 'attendance_date' => '2026-12-25']);
        $this->assertDatabaseMissing('attendances', ['employee_id' => $second->employee_id, 'attendance_date' => '2026-12-30']);
        $this->assertDatabaseHas('attendances', ['id' => $import->id]);
        $this->assertDatabaseCount('attendances', 5);
        foreach ([[$first, $firstRequest, '2026-12-25'], [$second, $secondRequest, '2026-12-30']] as [$employee, $request, $date]) {
            $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id,
                'attendance_date' => $date, 'check_in_at' => null, 'check_out_at' => null]);
            $this->assertSame('APPROVED', $request->fresh()->status);
            $this->assertStringContainsString('Catatan admin asli', $request->fresh()->admin_note);
            $this->assertStringContainsString('[Perbaikan tanggal mendatang', $request->fresh()->admin_note);
        }
        $files = Storage::disk('local')->allFiles('backups');
        $this->assertCount(1, $files);
        $backup = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertCount(2, $backup['days']);
        $this->assertCount(2, $backup['days'][0]['attendances']);
        $this->assertSame('PRESENT', $backup['days'][0]['facts'][0]['work_status']);
        $this->assertSame('Catatan admin asli', $backup['days'][0]['requests'][0]['admin_note']);
        $this->artisan(self::COMMAND, $this->commandOptions(true))->assertExitCode(0);
        $this->assertCount(1, Storage::disk('local')->allFiles('backups'));
    }

    public function test_employee_filter_limits_repairs(): void
    {
        [$first] = $this->fixture();
        [$second] = $this->fixture();
        $this->artisan(self::COMMAND, array_merge($this->commandOptions(true), ['--employee' => [$first->employee_id]]))->assertExitCode(0);
        $this->assertSame(0, Attendance::where('employee_id', $first->employee_id)->count());
        $this->assertSame(2, Attendance::where('employee_id', $second->employee_id)->count());
    }

    public function test_backup_failure_prevents_deletion(): void
    {
        [$employee, $request] = $this->fixture();
        $disk = Mockery::mock();
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->artisan(self::COMMAND, $this->commandOptions(true))->assertExitCode(1);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
    }

    public function test_rebuild_failure_rolls_back_deletion_and_audit_note(): void
    {
        [$employee, $request] = $this->fixture();
        $facts = Mockery::mock(AttendanceFactService::class);
        $facts->shouldReceive('refreshEmployeeDate')->once()->andThrow(new \RuntimeException('Refresh gagal'));
        $this->app->instance(AttendanceFactService::class, $facts);
        $this->artisan(self::COMMAND, $this->commandOptions(true))->assertExitCode(1);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
    }

    public function test_explicit_future_dates_are_required(): void
    {
        foreach ([[], ['--from' => '2026-12-19', '--to' => '2026-12-31'],
            ['--from' => '2026-12-18', '--to' => '2026-12-31'],
            ['--from' => '2026-12-30', '--to' => '2026-12-20'],
            ['--from' => '2026-12-32', '--to' => '2026-12-31']] as $options) {
            $this->artisan(self::COMMAND, $options)->assertExitCode(1);
        }
    }
}
