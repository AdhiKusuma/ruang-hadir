<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceDailyFact extends Model
{
    use HasFactory;

    protected $table = 'attendance_daily_facts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date:Y-m-d',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'face_score' => 'float',
            'late_minutes' => 'integer',
            'worked_minutes' => 'integer',
        ];
    }
}
