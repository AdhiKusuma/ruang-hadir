<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        Setting::updateOrCreate(['key' => 'geofence_enabled'], ['value' => 'true']);
        Setting::updateOrCreate(['key' => 'default_radius_m'], ['value' => (string) config('attendance.default_radius_m')]);

        $adminPin = (string) env('ADMIN_PIN', '');
        if ($adminPin !== '') {
            User::updateOrCreate(
                ['employee_id' => env('ADMIN_EMPLOYEE_ID', 'ADMIN-001')],
                [
                    'name' => env('ADMIN_NAME', 'Administrator'),
                    'department' => 'Administrator',
                    'branch' => 'Kantor Pusat',
                    'role' => 'admin',
                    'password' => Hash::make($adminPin),
                    'active' => true,
                ],
            );
        }
    }
}
