<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Office;
use App\Models\WorkSchedule;
use Illuminate\Support\Collection;

class TalentaAttendanceReport
{
    public const TOTALS = ['Hari kerja', 'Kehadiran', 'Hadir di luar hari kerja', 'Hari tanpa jadwal', 'Hari libur', 'Absent', 'Sakit', 'Cuti', 'Izin', 'Late Clock In', 'Early Clock Out', 'No Clock In', 'No Clock Out'];

    public const LEGEND = 'H = Hadir | A = Absence | LI = Late In | NCI = No Check In | NCO = No Check Out | DLK = Dinas Luar Kota | SDS = Sakit Dengan Surat Dokter | IZN = Izin | IPC = Izin Pulang Cepat | IPCAB = Izin Pulang Cepat After Break | IDT = Izin Datang Terlambat | IDTBB = Izin Datang Terlambat Before Break | CT = Cuti tahunan | CM = Cuti Menikah | CKM = Cuti Keluarga Meninggal | CL = Cuti Melahirkan | CIM = Cuti Istri Melahirkan atau Keguguran | EI = Early In | EO = Early Out';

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
                $holiday = $holidays->has($key);
                if ($holiday) {
                    $schedule = null;
                }
                $working = is_array($schedule);
                $scheduledDay = $working;
                $guard = $user->isSecurityGuard();
                // Flexible guards have no fixed clock-in/clock-out deadline.
                if ($guard) {
                    $working = false;
                }
                if ($scheduledDay) {
                    $totals[0]++;
                } elseif ($holiday) {
                    $totals[4]++;
                } else {
                    $totals[3]++;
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
                    $totals[$code === 'SDS' ? 6 : (in_array($code, ['CT', 'CM', 'CKM', 'CL', 'CIM']) ? 7 : 8)]++;

                    continue;
                }
                $codes = [];
                if ($realIn || $realOut) {
                    $codes[] = 'H';
                    $totals[1]++;
                    if (! $scheduledDay) {
                        $totals[2]++;
                    }
                    if (! $realIn) {
                        $codes[] = 'NCI';
                        $totals[11]++;
                    }
                    if (! $realOut && $due) {
                        $codes[] = 'NCO';
                        $totals[12]++;
                    }
                    if ($working && $realIn?->logged_at) {
                        if ($row['arrival'] === 'late') {
                            $codes[] = 'LI';
                            $totals[9]++;
                        } elseif ($realIn->logged_at->lt($date->copy()->setTimeFromTimeString($schedule['start']))) {
                            $codes[] = 'EI';
                        }
                    }
                    if ($working && $realOut?->logged_at && $realOut->logged_at->lt($date->copy()->setTimeFromTimeString($schedule['end']))) {
                        $codes[] = 'EO';
                        $totals[10]++;
                    }
                } elseif ($scheduledDay && $due) {
                    $codes = ['A', 'NCI'];
                    $totals[5]++;
                    $totals[11]++;
                }
                $cells[$key] = implode('/', $codes);
            }
            $result->push([
                'employee_id' => $user->employee_id, 'name' => $user->name,
                'unit' => $info['unit'] ?? $office?->office_type ?? '—',
                'office' => $office?->display_name ?: Office::displayName($group->first()['office_name']),
                'job' => $info['job'] ?? $user->department ?: '—', 'level' => $info['level'] ?? '—',
                'employment_status' => ($user->active ?? true) ? 'Aktif' : 'Nonaktif',
                'days' => $cells, 'totals' => $totals,
            ]);
        }

        return ['dates' => $dates, 'employees' => $result, 'legend' => self::LEGEND];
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
