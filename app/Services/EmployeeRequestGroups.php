<?php

namespace App\Services;

use App\Models\AttendanceRequest;
use Illuminate\Support\Collection;

class EmployeeRequestGroups
{
    public function group(Collection $requests): Collection
    {
        $buckets = $requests->groupBy(function (AttendanceRequest $request): string {
            if ($request->request_type !== 'ATTENDANCE_ERROR') {
                return 'single:'.$request->id;
            }
            if (preg_match('/^CORR-([a-f0-9-]{36})-\d{4}-\d{2}-\d{2}$/i', $request->request_id, $match)) {
                return 'batch:'.$request->employee_id.':'.$match[1];
            }
            // Read-only compatibility for ranges submitted before batch identifiers:
            // same employee, submission second, action, times, reason and attachment.
            // Only contiguous dates are combined below; approvals remain independent.
            return 'legacy:'.hash('sha256', json_encode([
                $request->employee_id, $request->submitted_at?->format('Y-m-d H:i:s'),
                $request->correction_action, $request->correction_time_in, $request->correction_time_out,
                $request->reason, $request->attachment_path,
                $request->submitted_at ? null : $request->id,
            ]));
        });
        $groups = collect();
        foreach ($buckets as $key => $bucket) {
            $current = collect();
            foreach ($bucket->sortBy(fn ($row) => $row->attendance_date->toDateString()) as $row) {
                $previous = $current->last();
                if (str_starts_with($key, 'legacy:') && $previous
                    && $previous->attendance_date->copy()->addDay()->toDateString() !== $row->attendance_date->toDateString()) {
                    $groups->push($current);
                    $current = collect();
                }
                $current->push($row);
            }
            if ($current->isNotEmpty()) $groups->push($current);
        }

        return $groups->sortByDesc(fn ($group) => $group->max(fn ($row) => $row->submitted_at?->getTimestamp() ?? 0))->values();
    }
}
