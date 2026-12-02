<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'request_id', 'submitted_at', 'attendance_date', 'employee_id',
        'employee_name', 'department', 'request_type', 'correction_action',
        'correction_time_in', 'correction_time_out', 'reason', 'attachment_path',
        'status', 'admin_note', 'reviewed_at', 'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'attendance_date' => 'date:Y-m-d',
            'reviewed_at' => 'datetime',
        ];
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
