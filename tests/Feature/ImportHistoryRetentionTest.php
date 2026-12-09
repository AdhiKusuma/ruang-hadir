<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\ImportBatch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportHistoryRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_uses_completion_date_and_keeps_recent_or_active_batches(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));
        $successCutoff = now()->subDays(90);
        $failureCutoff = now()->subDays(180);

        $expiredSuccess = $this->batch(['finished_at' => $successCutoff->copy()->subSecond()]);
        $expiredError = $this->batch(['error_count' => 1, 'finished_at' => $failureCutoff->copy()->subSecond()]);
        $stalled = $this->batch(['finished_at' => null, 'started_at' => now()->subDays(200), 'updated_at' => now()->subDays(181)]);
        $retained = [
            $this->batch(['finished_at' => $successCutoff]),
            $this->batch(['finished_at' => now()->subDays(89)]),
            $this->batch(['error_count' => 1, 'finished_at' => $failureCutoff]),
            $this->batch(['error_count' => 1, 'finished_at' => now()->subDays(179)]),
            $this->batch(['started_at' => now()->subDays(200), 'finished_at' => now()]),
            $this->batch(['finished_at' => null, 'started_at' => now()->subDays(200), 'updated_at' => now()]),
            $this->batch(['finished_at' => null, 'started_at' => now(), 'error_count' => 1]),
        ];

        $employee = User::factory()->create(['role' => 'employee']);
        Attendance::create(['attendance_date' => '2026-12-08', 'logged_at' => '2026-12-08 07:30:00', 'employee_id' => $employee->employee_id, 'employee_name' => $employee->name, 'action' => 'CHECK_IN']);
        AttendanceRequest::create(['request_id' => 'RETAIN-REQUEST', 'attendance_date' => '2026-12-08', 'submitted_at' => now(), 'employee_id' => $employee->employee_id, 'employee_name' => $employee->name, 'request_type' => 'CUTI', 'status' => 'APPROVED']);

        $this->artisan('imports:prune')->expectsOutput('3 riwayat import dibersihkan. Data absensi dan pengajuan tetap tersimpan.')->assertSuccessful();

        foreach ([$expiredSuccess, $expiredError, $stalled] as $batch) {
            $this->assertModelMissing($batch);
        }
        foreach ($retained as $batch) {
            $this->assertModelExists($batch);
        }
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseCount('attendance_requests', 1);
        $this->assertModelExists($employee);
    }

    public function test_dry_run_counts_expired_history_without_deleting_it(): void
    {
        $this->batch(['finished_at' => now()->subDays(91)]);
        $this->batch(['finished_at' => now()->subDays(30)]);

        $this->artisan('imports:prune --dry-run')
            ->expectsOutput('1 riwayat import melewati masa simpan. Tidak ada data dihapus.')
            ->assertSuccessful();

        $this->assertDatabaseCount('import_batches', 2);
    }

    public function test_cleanup_handles_more_than_one_chunk(): void
    {
        $expired = now()->subDays(100);
        ImportBatch::insert(array_fill(0, 501, [
            'filename' => 'old.csv', 'dataset' => 'attendance', 'error_count' => 0,
            'started_at' => $expired, 'finished_at' => $expired,
            'created_at' => $expired, 'updated_at' => $expired,
        ]));
        $retained = $this->batch();

        $this->artisan('imports:prune')->assertSuccessful();

        $this->assertDatabaseCount('import_batches', 1);
        $this->assertModelExists($retained);
    }

    private function batch(array $attributes = []): ImportBatch
    {
        return ImportBatch::forceCreate(array_merge([
            'filename' => 'history.csv', 'dataset' => 'attendance',
            'started_at' => now()->subDays(200), 'finished_at' => now(),
            'error_count' => 0, 'created_at' => now()->subDays(200), 'updated_at' => now(),
        ], $attributes));
    }
}
