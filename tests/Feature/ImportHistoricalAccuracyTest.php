<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use App\Services\SpreadsheetImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportHistoricalAccuracyTest extends TestCase
{
    use RefreshDatabase;

    public function test_historical_accuracy_is_preserved_and_reimport_does_not_duplicate_attendance(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        $file = tempnam(sys_get_temp_dir(), 'accuracy-').'.csv';
        $handle = fopen($file, 'w');
        fputcsv($handle, ['logged_at', 'attendance_date', 'employee_id', 'employee_name', 'action', 'accuracy_m'], ';', '"', '');
        foreach ([['CHECK_IN', '07:45:31', '115311.8743949'], ['CHECK_OUT', '16:37:40', '115057.8080436']] as [$action, $time, $accuracy]) {
            fputcsv($handle, ['2026-12-09 '.$time, '2026-12-09', $employee->employee_id, $employee->name, $action, $accuracy], ';', '"', '');
        }
        fclose($handle);
        try {
            $service = app(SpreadsheetImportService::class);
            $batch = $service->import($file, 'accuracy.csv', 'attendance', $actor);
            $this->assertSame(2, $batch->error_count);
            $this->assertDatabaseCount('attendances', 0);
            $batch = $service->import($file, 'accuracy.csv', 'attendance', $actor, null, true);
            $this->assertSame(0, $batch->error_count);
            $this->assertSame(2, $batch->rows_inserted);
            $this->assertEqualsWithDelta(115311.8743949, Attendance::where('action', 'CHECK_IN')->firstOrFail()->accuracy_m, 0.000001);
            $batch = $service->import($file, 'accuracy.csv', 'attendance', $actor, null, true);
            $this->assertSame(0, $batch->error_count);
            $this->assertDatabaseCount('attendances', 2);
            $batch = $service->import($file, 'accuracy.csv', 'attendance', $actor);
            $this->assertSame(2, $batch->error_count);
        } finally {
            unlink($file);
        }
    }

    public function test_invalid_and_negative_accuracy_remain_rejected(): void
    {
        $service = app(SpreadsheetImportService::class);
        foreach (['-1', 'not-a-number', '1e999'] as $accuracy) {
            $data = ['attendance_date' => '2026-12-09', 'logged_at' => '2026-12-09 07:45:31', 'employee_id' => 'TEST', 'employee_name' => 'Test', 'action' => 'CHECK_IN', 'accuracy_m' => $accuracy];
            try {
                (new \ReflectionMethod($service, 'validateAttendanceRow'))->invokeArgs($service, [&$data]);
                $this->fail('Invalid accuracy was accepted');
            } catch (\RuntimeException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
    }
}
