<?php

namespace App\Console\Commands;

use App\Models\Office;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AssignAmbiguousCashOffices extends Command
{
    protected $signature = 'offices:assign-legacy-cash {--apply : Simpan kantor pegawai yang telah teridentifikasi}';

    protected $description = 'Tetapkan kantor berkode pada pegawai dengan nama KanKas lama yang ambigu';

    // Identified from attendance locations or confirmed by the administrator.
    private const ASSIGNMENTS = [
        '117-042' => ['Kantor Kas Sidoharjo', '007002'],
        '117-045' => ['Kantor Kas Sidoharjo', '007002'],
        '117-047' => ['Kantor Kas Sidoharjo', '007002'],
        '117-057' => ['Kantor Kas Sidoharjo', '007002'],
        '118-006' => ['Kantor Kas Sidoharjo', '008006'],
        '118-007' => ['Kantor Kas Sidoharjo', '008006'],
        '118-027' => ['Kantor Kas Sidoharjo', '008006'],
        '118-083' => ['Kantor Kas Sidoharjo', '008006'],
        '118-084' => ['Kantor Kas Sidoharjo', '008006'],
        '118-095' => ['Kantor Kas Sidoharjo', '008006'],
        '118-103' => ['Kantor Kas Sidoharjo', '008006'],
        '118-049' => ['Kantor Kas Bulu', '011003'],
        '121-050' => ['Kantor Kas Bulu', '011003'],
        '121-058' => ['Kantor Kas Bulu', '011003'],
    ];

    public function handle(): int
    {
        $offices = Office::query()
            ->whereIn('office_code', array_values(array_unique(array_column(self::ASSIGNMENTS, 1))))
            ->where('active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get()
            ->keyBy('office_code');

        $changes = [];
        foreach (self::ASSIGNMENTS as $employeeId => [$branch, $officeCode]) {
            $employee = User::query()->where('role', 'employee')
                ->where('employee_id', $employeeId)
                ->where('branch', $branch)
                ->whereNull('office_id')
                ->first();
            $office = $offices->get($officeCode);
            if (! $employee || ! $office || $employee->allowedOffices()->exists()) {
                continue;
            }

            $changes[] = [$employee, $office];
            $this->line($employeeId.' → '.$office->office_name.' ('.$officeCode.')');
        }

        $this->info(count($changes).' pegawai dapat ditetapkan.');
        if (! $this->option('apply')) {
            $this->line('Jalankan dengan --apply untuk menyimpan penempatan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes): void {
            foreach ($changes as [$employee, $office]) {
                User::query()->whereKey($employee->id)->whereNull('office_id')->update(['office_id' => $office->id]);
            }
        });

        $this->info('Penempatan kantor tersimpan.');

        return self::SUCCESS;
    }
}
