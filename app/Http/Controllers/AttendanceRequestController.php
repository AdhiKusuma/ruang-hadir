<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Models\Notification;
use App\Models\User;
use App\Services\AttendanceFactService;
use App\Services\AttendanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AttendanceRequestController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceFactService $facts,
    ) {}

    public function approve(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless($attendanceRequest->status === 'PENDING', 409, 'Pengajuan sudah diproses.');

        try {
            if ($attendanceRequest->request_type === 'ATTENDANCE_ERROR') {
                $this->attendance->applyCorrection($attendanceRequest);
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
                    $this->facts->refreshEmployeeDateSafely($attendanceRequest->employee_id, $date);
                }
            }
        } catch (Throwable $error) {
            return back()->withErrors(['request' => $error->getMessage()]);
        }

        $this->notifyEmployee($attendanceRequest, 'APPROVED');

        return back()->with('success', 'Pengajuan disetujui.');
    }

    public function reject(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless($attendanceRequest->status === 'PENDING', 409, 'Pengajuan sudah diproses.');
        $validated = $request->validate(['admin_note' => ['required', 'string', 'max:500']]);
        $attendanceRequest->update([
            'status' => 'REJECTED',
            'admin_note' => $validated['admin_note'],
            'reviewed_at' => now(config('attendance.timezone')),
            'reviewed_by' => $request->user()->id,
        ]);

        $this->notifyEmployee($attendanceRequest, 'REJECTED');

        return back()->with('success', 'Pengajuan ditolak.');
    }

    public function downloadAttachment(Request $request, AttendanceRequest $attendanceRequest)
    {
        abort_unless(filled($attendanceRequest->attachment_path), 404);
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
            'CUTI'             => 'Cuti',
            'SAKIT'            => 'Izin sakit',
            'DINAS_LUAR'       => 'Dinas luar',
            'KLAIM'            => 'Penggantian biaya',
            'LEMBUR'           => 'Lembur',
            default            => ucwords(strtolower(str_replace('_', ' ', $attendanceRequest->request_type))),
        };

        $dateLabel = $attendanceRequest->attendance_date
            ? $attendanceRequest->attendance_date->locale('id')->translatedFormat('d M Y')
            : '—';

        if ($status === 'APPROVED') {
            $title = "Pengajuan {$typeLabel} disetujui";
            $body  = "Pengajuan {$typeLabel} Anda untuk tanggal {$dateLabel} telah disetujui.";
        } else {
            $title = "Pengajuan {$typeLabel} ditolak";
            $note  = $attendanceRequest->admin_note ? " Alasan: {$attendanceRequest->admin_note}" : '';
            $body  = "Pengajuan {$typeLabel} Anda untuk tanggal {$dateLabel} ditolak.{$note}";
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
