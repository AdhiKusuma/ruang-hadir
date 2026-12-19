<?php

namespace App\Models;

use Carbon\Carbon;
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
                LeaveType::query()->pluck('code')->map(
                    static fn ($code) => strtoupper(trim((string) $code)),
                )->all(),
            );
        } catch (\Throwable) {
            // Keep the built-in types available during an incomplete install.
        }

        return array_values(array_diff(array_unique(array_filter($types)), ['KLAIM', 'CLAIM', 'CLAIMS', 'REIMBURSEMENT', 'REIMBURSE', 'LEMBUR', 'OVERTIME', 'OVERTIME_REQUEST', 'ATTENDANCE_ERROR', 'OVERNIGHT']));
    }

    /**
     * Return a validation message when a Dinas Luar period violates its
     * weekly maximum. Existing approved rows are intentionally not changed;
     * this rule is applied when creating, importing, or approving a request.
     */
    public static function dinasLuarDateRangeError(Carbon|string $start, Carbon|string $end): ?string
    {
        $startDate = $start instanceof Carbon
            ? $start->copy()->startOfDay()
            : Carbon::parse($start, config('attendance.timezone'))->startOfDay();
        $endDate = $end instanceof Carbon
            ? $end->copy()->startOfDay()
            : Carbon::parse($end, config('attendance.timezone'))->startOfDay();

        if ($endDate->lt($startDate)) {
            return 'Tanggal selesai tidak boleh sebelum tanggal mulai.';
        }

        if ($startDate->isoWeekYear !== $endDate->isoWeekYear || $startDate->isoWeek !== $endDate->isoWeek) {
            return 'Periode Dinas Luar harus berada dalam minggu yang sama.';
        }

        if ($startDate->diffInDays($endDate) + 1 > 5) {
            return 'Periode Dinas Luar maksimal 5 hari dalam minggu yang sama.';
        }

        return null;
    }

    protected $fillable = [
        'request_id', 'submitted_at', 'attendance_date', 'start_date', 'end_date', 'employee_id',
        'employee_name', 'department', 'request_type', 'correction_action',
        'correction_time_in', 'correction_time_out', 'reason', 'attachment_path',
        'status', 'admin_note', 'reviewed_at', 'reviewed_by',
    ];

    public function isCorrectionRangeMember(): bool
    {
        if ($this->request_type !== 'ATTENDANCE_ERROR') {
            return false;
        }
        if ($this->start_date && $this->end_date && ! $this->start_date->isSameDay($this->end_date)) {
            return true;
        }
        $siblings = self::query()->where('employee_id', $this->employee_id)
            ->where('request_type', 'ATTENDANCE_ERROR')
            ->where('attendance_date', '!=', $this->attendance_date->toDateString());
        if (preg_match('/^CORR-([a-f0-9-]{36})-\d{4}-\d{2}-\d{2}$/i', (string) $this->request_id, $match)) {
            return $siblings->where('request_id', 'like', 'CORR-'.$match[1].'-%')->exists();
        }
        // Older ranges have daily rows sharing submission time and payload.
        if (! $this->submitted_at) {
            return false;
        }
        foreach (['submitted_at', 'correction_action', 'correction_time_in', 'correction_time_out', 'reason', 'attachment_path'] as $field) {
            $siblings->where($field, $this->getRawOriginal($field));
        }

        return $siblings->whereBetween('attendance_date', [
            $this->attendance_date->copy()->subDay()->toDateString(),
            $this->attendance_date->copy()->addDay()->toDateString(),
        ])->exists();
    }

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'attendance_date' => 'date:Y-m-d',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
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

    public function scopeOverlapping(Builder $query, string $from, string $to): Builder
    {
        return $query->whereRaw('DATE(COALESCE(start_date, attendance_date)) <= ?', [$to])
            ->whereRaw('DATE(COALESCE(end_date, start_date, attendance_date)) >= ?', [$from]);
    }

    public function scheduledAttendance(\Carbon\Carbon $date, array $schedule, string $action): Attendance
    {
        $record = new Attendance([
            'attendance_date' => $date->toDateString(),
            'employee_id' => $this->employee_id,
            'action' => $action,
            'source' => 'approved-leave-schedule',
            'attendance_status' => 'APPROVED_LEAVE',
        ]);
        // This is an unsaved report value. Preserve its timezone rather than
        // serializing to a timezone-less database string and re-casting as UTC.
        $record->setRawAttributes(array_merge($record->getAttributes(), [
            'logged_at' => $date->copy()->setTimeFromTimeString($schedule[$action === 'CHECK_IN' ? 'start' : 'end']),
        ]));

        return $record;
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'employee_id', 'employee_id');
    }
}
