<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Office;
use App\Models\WorkSchedule;
use Illuminate\Support\Collection;

class TalentaAttendanceReport
{
    public const TOTALS = ['Hari kerja', 'Kehadiran', 'Hari libur', 'Absent', 'Sakit', 'Cuti', 'Izin', 'Dinas luar kota', 'Terlambat', 'No Clock In', 'No Clock Out'];

    public const LEGEND = 'H = Hadir | A = Absence | LI = Terlambat | NCI = No Check In | NCO = No Clock Out | DLK = Dinas Luar Kota | SDS = Sakit | CT = Cuti';

    private const OPTIONAL_LEGEND = [
        'IZN' => 'Izin', 'IPC' => 'Izin Pulang Cepat', 'IPCAB' => 'Izin Pulang Cepat After Break',
        'IDT' => 'Izin Datang Terlambat', 'IDTBB' => 'Izin Datang Terlambat Before Break',
        'CM' => 'Cuti Menikah', 'CKM' => 'Cuti Keluarga Meninggal', 'CL' => 'Cuti Melahirkan',
        'CIM' => 'Cuti Istri Melahirkan atau Keguguran',
    ];

    public function build(Collection $rows, array $filters): array
    {
        $dates = collect();
        for ($date = $filters['from']->copy(); $date->lte($filters['to']); $date->addDay()) {
            $dates->push($date->copy());
        }
        $schedules = WorkSchedule::all()->keyBy('weekday');
        $holidays = Holiday::where('active', true)->whereBetween('holiday_date', [$filters['from']->toDateString(), $filters['to']->toDateString()])
            ->pluck('holiday_date')->map(fn ($date) => substr((string) $date, 0, 10))->flip();
        $offices = Office::all()->keyBy('id');
        $metadata = app(TalentaEmployeeMetadata::class)->read($rows->pluck('user')->unique('employee_id')->values());
        $now = now(config('attendance.timezone'));
        $result = collect();
        foreach ($rows->groupBy(fn ($row) => $row['user']->employee_id)->sortBy(fn ($group) => mb_strtolower($group->first()['user']->name)) as $group) {
            $user = $group->first()['user'];
            $byDate = $group->keyBy(fn ($row) => $row['date']->toDateString());
            $office = $offices->get($user->office_id);
            $info = $metadata[$user->employee_id] ?? [];
            $cells = [];
            $totals = array_fill(0, count(self::TOTALS), 0);
            $completeDays = 0;
            foreach ($dates as $date) {
                $key = $date->toDateString();
                $row = $byDate->get($key);
                if (! $row || $date->isAfter($now->copy()->startOfDay())) {
                    $cells[$key] = '';

                    continue;
                }
                $stored = $schedules->get($date->isoWeekday());
                $schedule = $stored
                    ? ($stored->active && $stored->clock_in && $stored->clock_out ? ['start' => substr($stored->clock_in, 0, 5), 'end' => substr($stored->clock_out, 0, 5)] : null)
                    : config('attendance.weekly_schedule.'.$date->isoWeekday());
                $guard = $user->isSecurityGuard();
                $sundayOff = $date->isSunday() && ! $guard;
                $holiday = $holidays->has($key);
                if ($holiday || $sundayOff) {
                    $schedule = null;
                }
                $working = is_array($schedule);
                $scheduledDay = $working;
                // Flexible guards have no fixed clock-in/clock-out deadline.
                if ($guard) {
                    $working = false;
                }
                if ($scheduledDay) {
                    $totals[0]++;
                } else {
                    // Include weekly rest days as well as configured holidays.
                    $totals[2]++;
                }
                if (! $scheduledDay && ! $guard) {
                    $cells[$key] = '';
                    continue;
                }
                $in = $row['check_in'];
                $out = $row['check_out'];
                $realIn = $in && $in->source !== 'approved-leave-schedule' ? $in : null;
                $realOut = $out && $out->source !== 'approved-leave-schedule' ? $out : null;
                $leave = $row['status'] === 'leave' && $scheduledDay;
                $due = $date->lt($now->copy()->startOfDay()) || ($working && $now->gte($date->copy()->setTimeFromTimeString($schedule['end'])));
                if ($leave) {
                    $code = $this->leaveCode((string) $row['request_type']);
                    $cells[$key] = $code;
                    $totalIndex = match ($code) {
                        'SDS' => 4,
                        'CT', 'CM', 'CKM', 'CL', 'CIM' => 5,
                        'DLK' => 7,
                        default => 6,
                    };
                    $totals[$totalIndex]++;

                    continue;
                }
                $codes = [];
                if ($realIn || $realOut) {
                    $codes[] = 'H';
                    $totals[1]++;
                    if ($realIn && $realOut) $completeDays++;
                    if (! $realIn) {
                        $codes[] = 'NCI';
                        $totals[9]++;
                    }
                    if (! $realOut && $due) {
                        $codes[] = 'NCO';
                        $totals[10]++;
                    }
                    if ($working && $realIn?->logged_at && $row['arrival'] === 'late') {
                        $codes[] = 'LI';
                        $totals[8]++;
                    }
                } elseif ($scheduledDay && $due) {
                    $codes = ['A'];
                    $totals[3]++;
                }
                $cells[$key] = implode('/', $codes);
            }
            // A monthly status filter selects employees without dropping other dates.
            $matchesStatus = match ($filters['status'] ?? '') {
                'present' => $totals[1] > 0,
                'complete' => $completeDays > 0,
                'late' => $totals[8] > 0,
                'leave' => $totals[4] + $totals[5] + $totals[6] + $totals[7] > 0,
                'absent' => $totals[3] > 0,
                'off' => $totals[2] > 0,
                default => true,
            };
            if (! $matchesStatus) continue;
            $result->push([
                'employee_id' => $user->employee_id, 'name' => $user->name,
                'unit' => $info['unit'] ?? '—',
                'office' => $office?->display_name ?: Office::displayName($group->first()['office_name']),
                'job' => $info['job'] ?? $user->department ?: '—', 'level' => $info['level'] ?? '—',
                'employment_status' => ($user->active ?? true) ? 'Aktif' : 'Nonaktif',
                'days' => $cells, 'totals' => $totals,
            ]);
        }

        $usedCodes = [];
        foreach ($result as $employee) {
            foreach ($employee['days'] as $codes) {
                foreach (explode('/', $codes) as $code) $usedCodes[$code] = true;
            }
        }
        $legend = self::LEGEND;
        foreach (self::OPTIONAL_LEGEND as $code => $label) {
            if (isset($usedCodes[$code])) $legend .= ' | '.$code.' = '.$label;
        }

        return ['dates' => $dates, 'employees' => $result, 'legend' => $legend];
    }

    private function leaveCode(string $type): string
    {
        $type = strtoupper(trim($type));

        return match ($type) {
            'DINAS_LUAR', 'DLK' => 'DLK', 'SAKIT', 'SDS' => 'SDS', 'CUTI', 'CT' => 'CT',
            'CM', 'CKM', 'CL', 'CIM', 'IPC', 'IPCAB', 'IDT', 'IDTBB', 'IZN' => $type,
            default => 'IZN',
        };
    }
}
