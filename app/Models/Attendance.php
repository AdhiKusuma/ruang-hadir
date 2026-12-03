<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Attendance extends Model
{
    use HasFactory;

    protected $fillable = [
        'attendance_date', 'logged_at', 'employee_id', 'employee_name',
        'department', 'action', 'note', 'latitude', 'longitude', 'accuracy_m',
        'source', 'user_agent', 'attendance_status', 'office_id', 'distance_m',
        'geofence_status', 'face_score', 'face_verified_at', 'face_model_version',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date:Y-m-d',
            'logged_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'distance_m' => 'float',
            'face_score' => 'float',
            'face_verified_at' => 'datetime',
        ];
    }

    /**
     * Application-level row-level security: admins may inspect all rows,
     * employees may inspect only their own employee_id.
     */
    public function scopeVisibleTo(Builder $query, User $viewer): Builder
    {
        return $viewer->isAdmin()
            ? $query
            : $query->where('employee_id', $viewer->employee_id);
    }

    public function office()
    {
        return $this->belongsTo(Office::class);
    }

    public function isCorrection(): bool
    {
        return strcasecmp((string) $this->source, 'attendance-error-approved') === 0
            || str_starts_with(strtolower((string) $this->note), 'koreksi clock');
    }
}
