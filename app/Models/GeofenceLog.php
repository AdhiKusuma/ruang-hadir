<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GeofenceLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'logged_at', 'employee_id', 'employee_name', 'department', 'branch',
        'expected_action', 'latitude', 'longitude',
        'accuracy_m', 'office_id', 'office_name', 'distance_m', 'radius_m',
        'status', 'source', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'logged_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'distance_m' => 'float',
            'radius_m' => 'integer',
        ];
    }
}
