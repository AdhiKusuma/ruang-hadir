<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Models\Attendance;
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
