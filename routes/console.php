<?php

use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\User;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('ruang:admin {employee_id?}', function (?string $employeeId = null) {
    $employeeId ??= env('ADMIN_EMPLOYEE_ID', 'ADMIN-001');
    $pin = $this->secret('PIN admin baru');
    $name = $this->ask('Nama admin', env('ADMIN_NAME', 'Administrator'));

    User::updateOrCreate(
        ['employee_id' => $employeeId],
        [
            'name' => $name,
            'department' => 'Administrator',
            'branch' => 'Kantor Pusat',
            'role' => 'admin',
            'password' => Hash::make($pin),
            'active' => true,
        ],
    );

    $this->info('Akun admin tersimpan: '.$employeeId);
})->purpose('Create or replace an administrator account without storing a plain PIN');

Artisan::command('ruang:duplicates', function () {
    $duplicates = Attendance::query()
        ->select('attendance_date', 'employee_id', 'action')
        ->groupBy('attendance_date', 'employee_id', 'action')
        ->havingRaw('COUNT(*) > 1')
        ->get();

    $this->info('Kunci duplikat: '.$duplicates->count());
    $this->line('Database memakai unique key tanggal + employee_id + action untuk data baru.');
})->purpose('Check duplicate attendance keys before a migration or cleanup');

Artisan::command('ruang:olap:refresh {--date=} {--from=} {--to=}', function (AttendanceFactService $facts) {
    $timezone = config('attendance.timezone');
    $dateOption = $this->option('date');

    if ($dateOption) {
        $date = Carbon::parse($dateOption, $timezone);
        $count = $facts->refreshDate($date);
        $this->info('Fact absensi diperbarui untuk '.$date->toDateString().': '.$count.' baris.');

        return;
    }

    $from = $this->option('from') ?: Attendance::query()->min('attendance_date') ?: now($timezone)->toDateString();
    $to = $this->option('to') ?: now($timezone)->toDateString();
    $fromDate = Carbon::parse($from, $timezone);
    $toDate = Carbon::parse($to, $timezone);
    $this->info('Membangun fact absensi dari '.$fromDate->toDateString().' sampai '.$toDate->toDateString().'...');
    $count = $facts->refreshRange($fromDate, $toDate);
    $this->info('Fact absensi selesai: '.$count.' baris diproses.');
})->purpose('Build or refresh the attendance OLAP read model');

Artisan::command('ruang:attendance:replay-overnight {--from=} {--to=} {--employee=} {--dry-run}', function (AttendanceService $attendance, AttendanceFactService $facts) {
    $query = AttendanceRequest::query()
        ->where('request_type', 'OVERNIGHT')
        ->where('status', 'APPROVED')
        ->when($this->option('from'), fn ($builder, $from) => $builder->whereDate('attendance_date', '>=', $from))
        ->when($this->option('to'), fn ($builder, $to) => $builder->whereDate('attendance_date', '<=', $to))
        ->when($this->option('employee'), fn ($builder, $employee) => $builder->where('employee_id', $employee))
        ->orderBy('id');

    $total = 0;
    $closed = 0;
    $skipped = 0;
    $affectedDates = [];
    $dryRun = (bool) $this->option('dry-run');

    $query->chunkById(100, function ($requests) use ($attendance, &$total, &$closed, &$skipped, &$affectedDates, $dryRun): void {
        foreach ($requests as $request) {
            $total++;
            if ($dryRun) {
                $this->line("{$request->request_id} · {$request->employee_id} · {$request->attendance_date->toDateString()}");

                continue;
            }

            if ($attendance->closeOvernight($request, false)) {
                $closed++;
                $affectedDates[] = ($request->start_date ?? $request->attendance_date)->toDateString();
                $affectedDates[] = ($request->end_date ?? $request->start_date ?? $request->attendance_date)->toDateString();
            } else {
                $skipped++;
            }
        }
    });

    if (! $dryRun && $affectedDates !== []) {
        $facts->refreshDatesSafely(array_unique($affectedDates));
    }

    $this->info(($dryRun ? 'Mode pemeriksaan: ' : '').$total.' pengajuan OVERNIGHT disetujui ditemukan.');
    if (! $dryRun) {
        $this->info("{$closed} clock out dibuat; {$skipped} dilewati karena sudah lengkap atau tidak ada clock in terbuka.");
    }
})->purpose('Replay automatic clock-out effects for approved overnight requests');

Schedule::command('ruang:olap:refresh --date=today')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('simpeg:sync-offices --apply')
    ->everyFiveMinutes()
    ->when(fn () => config('simpeg.sync_offices_enabled'))
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/simpeg-office-sync.log'));

// Prune notifications older than 90 days, runs daily at midnight.
Schedule::command('notifications:prune --days=90')
    ->dailyAt('00:30')
    ->withoutOverlapping();

Schedule::command('imports:prune')
    ->dailyAt('02:15')
    ->timezone(config('attendance.timezone', 'Asia/Jakarta'))
    ->withoutOverlapping(60);
