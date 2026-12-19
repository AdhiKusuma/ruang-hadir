<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AttendanceRequestController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceFactService $facts,
        private readonly AdminScopeService $adminScope,
    ) {}

    public function approve(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $attendanceRequest);
        if ($attendanceRequest->status !== 'PENDING') {
            return $this->alreadyReviewed($attendanceRequest);
        }

        try {
            $affectedDates = [];
            if (! $this->approveOne($request, $attendanceRequest, true, $affectedDates)) {
                return $this->alreadyReviewed($attendanceRequest);
            }
        } catch (Throwable $error) {
            return back()->withErrors(['request' => $error->getMessage()]);
        }

        $this->notifyEmployee($attendanceRequest, 'APPROVED');

        return back()->with('success', 'Pengajuan disetujui.');
    }

    public function approveAll(Request $request): RedirectResponse
    {
        $processed = 0;
        $failed = 0;
        $affectedDates = [];

        $this->pendingApprovalQuery($request)
            ->orderBy('id')
            ->chunkById(100, function ($requests) use ($request, &$processed, &$failed, &$affectedDates): void {
                foreach ($requests as $attendanceRequest) {
                    try {
                        if ($this->approveOne($request, $attendanceRequest, false, $affectedDates)) {
                            $this->notifyEmployee($attendanceRequest, 'APPROVED');
                            $processed++;
                        }
                    } catch (Throwable $error) {
                        $failed++;
                        report($error);
                    }
                }
            });

        if ($affectedDates !== []) {
            $this->facts->refreshDatesSafely(array_unique($affectedDates));
        }

        if ($processed === 0 && $failed === 0) {
            return back()->with('success', 'Tidak ada pengajuan menunggu yang sesuai filter.');
        }

        $message = $processed.' pengajuan berhasil disetujui.';
        if ($failed > 0) {
            $message .= ' '.$failed.' pengajuan gagal diproses dan tetap perlu diperiksa.';
        }

        return back()->with('success', $message);
    }

    public function reject(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $attendanceRequest);
        if ($attendanceRequest->status !== 'PENDING') {
            return $this->alreadyReviewed($attendanceRequest);
        }
        $validated = $request->validate(['admin_note' => ['required', 'string', 'max:500']]);
        $updated = DB::transaction(function () use ($request, $attendanceRequest, $validated): bool {
            $locked = AttendanceRequest::query()->lockForUpdate()->findOrFail($attendanceRequest->id);
            $this->authorizeRequest($request, $locked);
            if ($locked->status !== 'PENDING') {
                $attendanceRequest->setRawAttributes($locked->getAttributes(), true);

                return false;
            }
            $locked->update([
                'status' => 'REJECTED', 'admin_note' => $validated['admin_note'],
                'reviewed_at' => now(config('attendance.timezone')), 'reviewed_by' => $request->user()->id,
            ]);
            $attendanceRequest->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
        if (! $updated) {
            return $this->alreadyReviewed($attendanceRequest);
        }

        $this->notifyEmployee($attendanceRequest, 'REJECTED');

        return back()->with('success', 'Pengajuan ditolak.');
    }

    public function downloadAttachment(Request $request, AttendanceRequest $attendanceRequest)
    {
        $this->authorizeRequest($request, $attendanceRequest);
        abort_unless(filled($attendanceRequest->attachment_path), 404);
        $attachment = trim($attendanceRequest->attachment_path);
        if (filter_var($attachment, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($attachment, PHP_URL_SCHEME)), ['https', 'http'], true)) {
            if ($request->boolean('preview')) {
                return response()->json(['external_url' => $attachment], 200, ['Cache-Control' => 'private, no-store']);
            }

            return redirect()->away($attachment);
        }
        abort_unless(Storage::disk('local')->exists($attendanceRequest->attachment_path), 404);

        $extension = pathinfo($attendanceRequest->attachment_path, PATHINFO_EXTENSION) ?: 'bin';

        if ($request->boolean('preview')) {
            $mime = Storage::disk('local')->mimeType($attendanceRequest->attachment_path);
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true), 415);

            return Storage::disk('local')->response(
                $attendanceRequest->attachment_path,
                'lampiran.'.$extension,
                ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
                'inline',
            );
        }

        return Storage::disk('local')->download(
            $attendanceRequest->attachment_path,
            'lampiran-'.$attendanceRequest->request_id.'.'.$extension,
        );
    }

    // ── Private helpers ────────────────────────────────────────────────────

    private function alreadyReviewed(AttendanceRequest $attendanceRequest): RedirectResponse
    {
        $label = $attendanceRequest->status === 'APPROVED' ? 'disetujui' : 'ditolak';

        return redirect()->route('admin.approvals', [
            'approval_status' => $attendanceRequest->status, 'approval_selected' => $attendanceRequest->id,
        ])->with('success', 'Pengajuan ini sudah '.$label.' sebelumnya. Data tidak diproses ulang.');
    }

    private function approveOne(Request $request, AttendanceRequest $attendanceRequest, bool $refreshFacts, array &$affectedDates): bool
    {
        $dates = [];
        $updated = DB::transaction(function () use ($request, $attendanceRequest, &$dates): bool {
            $locked = AttendanceRequest::query()->lockForUpdate()->findOrFail($attendanceRequest->id);
            $this->authorizeRequest($request, $locked);
            if ($locked->status !== 'PENDING') {
                $attendanceRequest->setRawAttributes($locked->getAttributes(), true);

                return false;
            }
            $this->applyApproval($request, $locked, false, $dates);
            $attendanceRequest->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
        if ($updated) {
            $affectedDates = array_merge($affectedDates, $dates);
            if ($refreshFacts && $dates !== []) {
                $this->facts->refreshDatesSafely(array_unique($dates));
            }
        }

        return $updated;
    }

    private function applyApproval(Request $request, AttendanceRequest $attendanceRequest, bool $refreshFacts, array &$affectedDates): void
    {

        if ($attendanceRequest->request_type === 'DINAS_LUAR') {
            $from = $attendanceRequest->start_date ?? $attendanceRequest->attendance_date;
            $to = $attendanceRequest->end_date ?? $from;
            $rangeError = AttendanceRequest::dinasLuarDateRangeError($from, $to);
            if ($rangeError !== null) {
                throw new \RuntimeException($rangeError);
            }
        }

        if ($attendanceRequest->request_type === 'ATTENDANCE_ERROR') {
            $this->attendance->applyCorrection($attendanceRequest, $refreshFacts);
            $affectedDates[] = $attendanceRequest->attendance_date->toDateString();
        }

        if ($attendanceRequest->request_type === 'OVERNIGHT'
            && $this->attendance->closeOvernight($attendanceRequest, $refreshFacts)) {
            $affectedDates[] = ($attendanceRequest->start_date ?? $attendanceRequest->attendance_date)->toDateString();
            $affectedDates[] = ($attendanceRequest->end_date ?? $attendanceRequest->start_date ?? $attendanceRequest->attendance_date)->toDateString();
        }

        $attendanceRequest->update([
            'status' => 'APPROVED',
            'admin_note' => $request->string('admin_note')->toString() ?: null,
            'reviewed_at' => now(config('attendance.timezone')),
            'reviewed_by' => $request->user()->id,
        ]);

        if (in_array($attendanceRequest->request_type, AttendanceRequest::leaveRequestTypes(), true)) {
            $from = $attendanceRequest->start_date ?? $attendanceRequest->attendance_date;
            $to = $attendanceRequest->end_date ?? $from;
            for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                $affectedDates[] = $date->toDateString();
                if ($refreshFacts) {
                    $this->facts->refreshEmployeeDateSafely($attendanceRequest->employee_id, $date);
                }
            }
        }
    }

    private function pendingApprovalQuery(Request $request): Builder
    {
        $search = trim($request->string('approval_search')->toString());
        $requestType = strtoupper($request->string('approval_type')->toString());
        $officeId = trim($request->string('approval_office')->toString());
        $from = $this->approvalDate($request, 'approval_from');
        $to = $this->approvalDate($request, 'approval_to');
        $filterableTypes = array_merge(
            AttendanceRequest::leaveRequestTypes(),
            ['ATTENDANCE_ERROR', 'OVERNIGHT', 'KLAIM', 'LEMBUR'],
            LeaveType::query()->where('active', true)->pluck('code')->map(fn ($code) => strtoupper((string) $code))->all(),
        );

        if ($from !== null && $to !== null && $from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $query = AttendanceRequest::query()
            ->where('status', 'PENDING')
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('employee_name', 'like', '%'.$search.'%')
                    ->orWhere('employee_id', 'like', '%'.$search.'%')
                    ->orWhere('department', 'like', '%'.$search.'%')
                    ->orWhere('request_id', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%');
            }))
            ->when($officeId !== '' && ctype_digit($officeId), fn ($query) => $query->whereHas('user', function ($userQuery) use ($officeId) {
                $userQuery->where('office_id', (int) $officeId)
                    ->orWhereHas('allowedOffices', fn ($officeQuery) => $officeQuery->whereKey((int) $officeId));
            }))
            ->when(in_array($requestType, array_unique($filterableTypes), true), fn ($query) => $query->where('request_type', $requestType))
            ->when($from !== null, fn ($query) => $query->whereDate('attendance_date', '>=', $from->toDateString()))
            ->when($to !== null, fn ($query) => $query->whereDate('attendance_date', '<=', $to->toDateString()));

        return $this->adminScope->scopeRequestQuery($query, $request->user());
    }

    private function authorizeRequest(Request $request, AttendanceRequest $attendanceRequest): void
    {
        $employee = $attendanceRequest->user()->first();
        abort_unless($this->adminScope->allowsEmployee($request->user(), $employee), 403, 'Pengajuan berada di luar cakupan admin Anda.');
    }

    private function approvalDate(Request $request, string $key): ?Carbon
    {
        $value = trim($request->string($key)->toString());
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value, config('attendance.timezone'))->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function notifyEmployee(AttendanceRequest $attendanceRequest, string $status): void
    {
        $employee = User::query()
            ->where('employee_id', $attendanceRequest->employee_id)
            ->where('role', 'employee')
            ->first();

        if (! $employee) {
            return;
        }

        $typeLabel = match ($attendanceRequest->request_type) {
            'ATTENDANCE_ERROR' => 'Koreksi absensi',
            'CUTI' => 'Cuti',
            'SAKIT' => 'Izin sakit',
            'DINAS_LUAR' => 'Dinas luar',
            'OVERNIGHT' => 'Lintas hari',
            'KLAIM' => 'Penggantian biaya',
            'LEMBUR' => 'Lembur',
            default => ucwords(strtolower(str_replace('_', ' ', $attendanceRequest->request_type))),
        };

        $dateLabel = $attendanceRequest->attendance_date
            ? $attendanceRequest->attendance_date->locale('id')->translatedFormat('d M Y')
            : '—';

        if ($status === 'APPROVED') {
            $title = "Pengajuan {$typeLabel} disetujui";
            $body = "Pengajuan {$typeLabel} Anda untuk tanggal {$dateLabel} telah disetujui.";
        } else {
            $title = "Pengajuan {$typeLabel} ditolak";
            $note = $attendanceRequest->admin_note ? " Alasan: {$attendanceRequest->admin_note}" : '';
            $body = "Pengajuan {$typeLabel} Anda untuk tanggal {$dateLabel} ditolak.{$note}";
        }

        try {
            Notification::deliver(
                userId: $employee->id,
                kind: 'request',
                sourceId: $attendanceRequest->id,
                title: $title,
                body: $body,
            );
        } catch (Throwable) {
            // Non-critical — never fail the approval because of a notif error.
        }
    }
}
