<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceDailyFact;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class RepairHolidayCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'attendance:repair-holiday-corrections';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 12:00:00', 'Asia/Jakarta'));
        Storage::fake('local');
    }

    private function oldRange(): array
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $batch = (string) str()->uuid();
        foreach (['2026-12-12', '2026-12-13'] as $date) {
            $request = AttendanceRequest::create([
                'request_id' => 'CORR-'.$batch.'-'.$date, 'employee_id' => $employee->employee_id,
                'employee_name' => $employee->name, 'request_type' => 'ATTENDANCE_ERROR',
                'attendance_date' => $date, 'start_date' => $date, 'end_date' => $date,
                'submitted_at' => now(), 'reviewed_at' => now(), 'status' => 'APPROVED',
                'correction_action' => 'BOTH', 'correction_time_in' => '07:45', 'correction_time_out' => '16:00',
                'reason' => 'Rentang lama', 'admin_note' => 'Catatan admin asli',
            ]);
        }
        $records = collect();
        foreach (['CHECK_IN' => '07:45', 'CHECK_OUT' => '16:00'] as $action => $time) {
            $records->push(Attendance::create([
                'employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
                'attendance_date' => '2026-12-13', 'logged_at' => '2026-12-13 '.$time,
                'action' => $action, 'source' => 'attendance-error-approved',
                'note' => 'Koreksi '.($action === 'CHECK_IN' ? 'clock in' : 'clock out').' disetujui admin: Rentang lama',
            ]));
        }
        app(AttendanceFactService::class)->refreshEmployeeDate($employee->employee_id, '2026-12-13');

        return [$employee, $request, $records];
    }

    private function commandOptions(User $employee, bool $apply = false): array
    {
        return ['--from' => '2026-12-12', '--to' => '2026-12-13', '--employee' => [$employee->employee_id], '--apply' => $apply];
    }

    public function test_preview_does_not_modify_any_data_or_create_a_backup(): void
    {
        [$employee, $request] = $this->oldRange();
        $before = $request->fresh()->getAttributes();
        $this->artisan(self::COMMAND, $this->commandOptions($employee))->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_apply_backs_up_repairs_only_selected_employee_and_is_safe_to_repeat(): void
    {
        [$employee, $request, $records] = $this->oldRange();
        [$other] = $this->oldRange();
        $workday = Attendance::create(['employee_id' => $employee->employee_id, 'employee_name' => $employee->name,
            'attendance_date' => '2026-12-12', 'logged_at' => '2026-12-12 07:45', 'action' => 'CHECK_IN',
            'source' => 'attendance-error-approved', 'note' => 'Koreksi clock in disetujui admin: Rentang lama']);
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(0);
        foreach ($records as $record) $this->assertDatabaseMissing('attendances', ['id' => $record->id]);
        $this->assertDatabaseHas('attendances', ['id' => $workday->id]);
        $this->assertSame(2, Attendance::where('employee_id', $other->employee_id)->count());
        $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'work_status' => 'OFF', 'check_in_at' => null, 'check_out_at' => null]);
        $this->assertSame('APPROVED', $request->fresh()->status);
        $this->assertStringContainsString('Catatan admin asli', $request->fresh()->admin_note);
        $this->assertStringContainsString('[Perbaikan hari libur', $request->fresh()->admin_note);
        $files = Storage::disk('local')->allFiles('backups');
        $this->assertCount(1, $files);
        $backup = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertCount(2, $backup['days'][0]['attendances']);
        $this->assertSame('PRESENT', $backup['days'][0]['facts'][0]['work_status']);
        $this->assertSame('Catatan admin asli', $backup['days'][0]['requests'][0]['admin_note']);
        $note = $request->fresh()->admin_note;
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(0);
        $this->assertSame($note, $request->fresh()->admin_note);
        $this->assertCount(1, Storage::disk('local')->allFiles('backups'));
    }

    public function test_real_attendance_metadata_updated_rows_and_single_date_corrections_are_preserved(): void
    {
        foreach (['source', 'gps', 'updated', 'single', 'note'] as $case) {
            [$employee, $request, $records] = $this->oldRange();
            if ($case === 'source') $records[0]->update(['source' => 'browser-geolocation']);
            if ($case === 'gps') $records[0]->update(['latitude' => -7.0]);
            if ($case === 'updated') $records[0]->forceFill(['created_at' => now()->subDay()])->save();
            if ($case === 'single') AttendanceRequest::where('employee_id', $employee->employee_id)->where('attendance_date', '2026-12-12')->delete();
            if ($case === 'note') $records[0]->update(['note' => 'Asal koreksi tidak jelas']);
            $before = $request->fresh()->getAttributes();
            $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(0);
            $this->assertSame(2, Attendance::where('employee_id', $employee->employee_id)->count());
            $this->assertSame($before, $request->fresh()->getAttributes());
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_regular_employee_sunday_is_repaired_even_when_global_schedule_is_active(): void
    {
        [$employee] = $this->oldRange();
        WorkSchedule::updateOrCreate(['weekday' => 7], ['active' => true, 'clock_in' => '08:00', 'clock_out' => '13:00']);
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(0);
        $this->artisan(self::COMMAND, array_merge($this->commandOptions($employee, true), ['--include-skipped' => true]))->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_guard_sunday_is_preserved_even_with_include_skipped(): void
    {
        [$employee, $request] = $this->oldRange();
        $employee->update(['department' => 'Satpam']);
        $before = $request->fresh()->getAttributes();
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(0);
        $this->artisan(self::COMMAND, array_merge($this->commandOptions($employee, true), ['--include-skipped' => true]))->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'work_status' => 'PRESENT']);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_guard_corrections_on_other_holidays_are_also_preserved(): void
    {
        [$employee, $request, $records] = $this->oldRange();
        $employee->update(['department' => 'Satpam']);
        $request->update(['request_id' => str_replace('2026-12-13', '2026-12-14', $request->request_id),
            'attendance_date' => '2026-12-14', 'start_date' => '2026-12-14', 'end_date' => '2026-12-14']);
        foreach ($records as $record) $record->update(['attendance_date' => '2026-12-14', 'logged_at' => $record->logged_at->copy()->addDay()]);
        Holiday::create(['holiday_date' => '2026-12-14', 'name' => 'Libur uji', 'active' => true]);
        $options = array_merge($this->commandOptions($employee, true), ['--to' => '2026-12-14', '--include-skipped' => true]);
        $this->artisan(self::COMMAND, $options)->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_include_skipped_repairs_old_corrections_and_backs_up_the_selection_reason(): void
    {
        foreach (['gps', 'updated', 'single', 'note'] as $case) {
            [$employee, $request, $records] = $this->oldRange();
            if ($case === 'gps') $records[0]->update(['latitude' => -7.0, 'office_id' => $employee->office_id]);
            if ($case === 'updated') $records[0]->forceFill(['created_at' => now()->subDay()])->save();
            if ($case === 'single') AttendanceRequest::where('employee_id', $employee->employee_id)->where('attendance_date', '2026-12-12')->delete();
            if ($case === 'note') $records[0]->update(['note' => 'Keterangan lama']);
            $options = array_merge($this->commandOptions($employee), ['--include-skipped' => true]);
            $this->artisan(self::COMMAND, $options)->assertExitCode(0);
            $this->assertSame(2, Attendance::where('employee_id', $employee->employee_id)->count());
            $this->artisan(self::COMMAND, array_merge($options, ['--apply' => true]))->assertExitCode(0);
            $this->assertSame(0, Attendance::where('employee_id', $employee->employee_id)->count());
            $this->assertSame('APPROVED', $request->fresh()->status);
            $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id,
                'attendance_date' => '2026-12-13', 'work_status' => 'OFF']);
        }
        $files = Storage::disk('local')->allFiles('backups');
        $this->assertCount(4, $files);
        foreach ($files as $file) {
            $backup = json_decode(Storage::disk('local')->get($file), true);
            $this->assertTrue($backup['include_skipped']);
            $this->assertNotEmpty($backup['days'][0]['expanded_selection_reason']);
            $this->assertCount(2, $backup['days'][0]['attendances']);
        }
    }

    public function test_include_skipped_preserves_real_attendance_on_mixed_source_dates(): void
    {
        [$employee, $request, $records] = $this->oldRange();
        $records[0]->update(['source' => 'browser-geolocation', 'latitude' => -7.0]);
        $before = $records[0]->fresh()->getAttributes();
        $this->artisan(self::COMMAND, array_merge($this->commandOptions($employee, true), ['--include-skipped' => true]))->assertExitCode(0);
        $this->assertSame($before, $records[0]->fresh()->getAttributes());
        $this->assertDatabaseMissing('attendances', ['id' => $records[1]->id]);
        $this->assertDatabaseHas('attendance_daily_facts', ['employee_id' => $employee->employee_id,
            'attendance_date' => '2026-12-13', 'work_status' => 'PRESENT', 'check_out_at' => null]);
        $file = Storage::disk('local')->allFiles('backups')[0];
        $backup = json_decode(Storage::disk('local')->get($file), true);
        $this->assertCount(1, $backup['days'][0]['attendances']);
        $this->assertCount(1, $backup['days'][0]['preserved_attendances']);
        $this->assertSame($records[0]->id, $backup['days'][0]['preserved_attendances'][0]['id']);
    }

    public function test_include_skipped_does_not_delete_a_day_with_only_real_attendance(): void
    {
        [$employee, $request, $records] = $this->oldRange();
        foreach ($records as $record) $record->update(['source' => 'browser-geolocation']);
        $this->artisan(self::COMMAND, array_merge($this->commandOptions($employee, true), ['--include-skipped' => true]))->assertExitCode(0);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_failed_backup_prevents_deletion(): void
    {
        [$employee, $request] = $this->oldRange();
        $disk = Mockery::mock();
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(1);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
    }

    public function test_fact_refresh_failure_rolls_back_deletions_and_annotations(): void
    {
        [$employee, $request] = $this->oldRange();
        $facts = Mockery::mock(AttendanceFactService::class);
        $facts->shouldReceive('refreshEmployeeDate')->once()->andThrow(new \RuntimeException('Refresh gagal'));
        $this->app->instance(AttendanceFactService::class, $facts);
        $this->artisan(self::COMMAND, $this->commandOptions($employee, true))->assertExitCode(1);
        $this->assertDatabaseCount('attendances', 2);
        $this->assertSame('Catatan admin asli', $request->fresh()->admin_note);
        $this->assertSame('PRESENT', AttendanceDailyFact::where('employee_id', $employee->employee_id)->first()->work_status);
    }

    public function test_dates_must_be_explicit_valid_ordered_and_not_future(): void
    {
        foreach ([[], ['--from' => '2026-02-30', '--to' => '2026-12-13'],
            ['--from' => '2026-12-13', '--to' => '2026-12-12'],
            ['--from' => '2026-12-12', '--to' => '2026-12-20']] as $options) {
            $this->artisan(self::COMMAND, $options)->assertExitCode(1);
        }
    }
}
