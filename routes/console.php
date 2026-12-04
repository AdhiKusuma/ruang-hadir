<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\Attendance;
use App\Services\AttendanceFactService;
use Carbon\Carbon;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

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

    $this->info('Akun admin tersimpan: ' . $employeeId);
})->purpose('Create or replace an administrator account without storing a plain PIN');

Artisan::command('ruang:duplicates', function () {
    $duplicates = Attendance::query()
        ->select('attendance_date', 'employee_id', 'action')
        ->groupBy('attendance_date', 'employee_id', 'action')
        ->havingRaw('COUNT(*) > 1')
        ->get();

    $this->info('Kunci duplikat: ' . $duplicates->count());
    $this->line('Database memakai unique key tanggal + employee_id + action untuk data baru.');
})->purpose('Check duplicate attendance keys before a migration or cleanup');

Artisan::command('ruang:olap:refresh {--date=} {--from=} {--to=}', function (AttendanceFactService $facts) {
    $timezone = config('attendance.timezone');
    $dateOption = $this->option('date');

    if ($dateOption) {
        $date = Carbon::parse($dateOption, $timezone);
        $count = $facts->refreshDate($date);
        $this->info('Fact absensi diperbarui untuk ' . $date->toDateString() . ': ' . $count . ' baris.');
        return;
    }

    $from = $this->option('from') ?: Attendance::query()->min('attendance_date') ?: now($timezone)->toDateString();
    $to = $this->option('to') ?: now($timezone)->toDateString();
    $fromDate = Carbon::parse($from, $timezone);
    $toDate = Carbon::parse($to, $timezone);
    $this->info('Membangun fact absensi dari ' . $fromDate->toDateString() . ' sampai ' . $toDate->toDateString() . '...');
    $count = $facts->refreshRange($fromDate, $toDate);
    $this->info('Fact absensi selesai: ' . $count . ' baris diproses.');
})->purpose('Build or refresh the attendance OLAP read model');

Schedule::command('ruang:olap:refresh --date=today')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Prune notifications older than 90 days, runs daily at midnight.
Schedule::command('notifications:prune --days=90')
    ->dailyAt('00:30')
    ->withoutOverlapping();
