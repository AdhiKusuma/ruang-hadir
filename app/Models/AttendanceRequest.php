<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceRequest extends Model
{
    use HasFactory;

    /**
     * Request types that represent an employee's approved absence.
     *
     * Claims, overtime, corrections, and overnight requests are handled by
     * their own workflows and must not change an attendance row to LEAVE.
     */
    public static function leaveRequestTypes(): array
    {
        $types = ['SAKIT', 'CUTI', 'DINAS_LUAR'];

        try {
            $types = array_merge(
                $types,
                LeaveType::query()->where('active', true)->pluck('code')->map(
                    static fn ($code) => strtoupper(trim((string) $code)),
                )->all(),
            );
        } catch (\Throwable) {
            // Keep the built-in types available during an incomplete install.
        }

        return array_values(array_unique(array_filter($types)));
    }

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

    /**
     * Application-level row-level security for request history.
     */
    public function scopeVisibleTo(Builder $query, User $viewer): Builder
    {
        return $viewer->isAdmin()
            ? $query
            : $query->where('employee_id', $viewer->employee_id);
    }

    public function scopeApprovedLeave(Builder $query): Builder
    {
        return $query
            ->where('status', 'APPROVED')
            ->whereIn('request_type', self::leaveRequestTypes());
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
