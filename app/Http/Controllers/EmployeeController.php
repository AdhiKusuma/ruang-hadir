<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\Document;
use App\Models\LeaveType;
use App\Models\Holiday;
use App\Models\WorkSchedule;
use App\Models\Notification;
use App\Services\AttendanceService;
use App\Services\FaceRecognitionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly FaceRecognitionService $faces,
    ) {}

    public function dashboard(Request $request): View
    {
        $date = $this->requestDate($request, 'date') ?? Carbon::now(config('attendance.timezone'))->startOfDay();
        $assignedOffice = $request->user()->assignedOffice;

        // Keep the request history independent from the attendance date shown
        // on the dashboard. An approved request for tomorrow must still be
        // visible today when the employee opens the notification.
        $periodStart = $date->copy()->subDays(60)->toDateString();
        $periodEnd   = $date->toDateString();
        $request->validate(['history_month' => ['bail', 'nullable', 'date_format:Y-m', function ($attribute, $value, $fail): void {
            if ($value > now(config('attendance.timezone'))->format('Y-m')) {
                $fail('Bulan riwayat tidak boleh melebihi bulan berjalan.');
            }
        }]], ['history_month.date_format' => 'Bulan riwayat tidak valid. Pilih bulan dan tahun yang tersedia.']);
        $historyMonth = Carbon::createFromFormat('!Y-m', $request->input('history_month') ?: $date->format('Y-m'), config('attendance.timezone'));
        $historyStart = $historyMonth->toDateString();
        $historyEnd = $historyMonth->copy()->endOfMonth()->min(now(config('attendance.timezone')))->toDateString();

        $requests = AttendanceRequest::query()
            ->visibleTo($request->user())
            ->latest('submitted_at')
            ->get();

        $requestGroups = app(\App\Services\EmployeeRequestGroups::class)->group($requests)->take(10);
        $requests = $requestGroups->flatten(1);

        $periodRequests = AttendanceRequest::query()
            ->visibleTo($request->user())
            ->where(fn ($query) => $query->where(fn ($range) => $range->overlapping($periodStart, $periodEnd))
                ->orWhere(fn ($range) => $range->overlapping($historyStart, $historyEnd)))
            ->get();

        $historyLeaveByDate = collect();
        foreach ($periodRequests->where('status', 'APPROVED')->whereIn('request_type', AttendanceRequest::leaveRequestTypes())->sortByDesc('submitted_at') as $leave) {
            foreach ([[$periodStart, $periodEnd], [$historyStart, $historyEnd]] as [$rangeStart, $rangeEnd]) {
                $start = ($leave->start_date ?? $leave->attendance_date)->copy()->max(Carbon::parse($rangeStart));
                $end = ($leave->end_date ?? $leave->start_date ?? $leave->attendance_date)->copy()->min(Carbon::parse($rangeEnd));
                for ($day = $start->startOfDay(); $day->lte($end); $day->addDay()) {
                    if (! $historyLeaveByDate->has($day->toDateString())) {
                        $historyLeaveByDate->put($day->toDateString(), $leave);
                    }
                }
            }
        }

        $historyScheduleByDate = collect();
        $calendarDates = collect();
        foreach ([[$periodStart, $periodEnd], [$historyStart, $historyEnd]] as [$rangeStart, $rangeEnd]) {
            for ($day = Carbon::parse($rangeStart, config('attendance.timezone')); $day->toDateString() <= $rangeEnd; $day->addDay()) {
                $calendarDates->put($day->toDateString(), $day->copy());
            }
        }
        $workSchedules = WorkSchedule::query()->get()->keyBy('weekday');
        $holidays = Holiday::query()->where('active', true)->whereIn('holiday_date', $calendarDates->keys()->all())
            ->pluck('holiday_date')->map(fn ($day) => substr((string) $day, 0, 10))->flip();
        $calendarWorkingDays = collect();
        foreach ($calendarDates as $day) {
            $stored = $workSchedules->get($day->isoWeekday());
            $working = $stored
                ? $stored->active && $stored->clock_in && $stored->clock_out
                : is_array(config('attendance.weekly_schedule.'.$day->isoWeekday()));
            $calendarWorkingDays->put($day->toDateString(), (bool) $working && ! $holidays->has($day->toDateString()));
        }
        $historyScheduleByDate = $calendarWorkingDays->filter(fn ($working, $day) => $day >= $historyStart && $day <= $historyEnd);
        // Leave ranges include calendar dates, but non-working dates remain holidays in the portal.
        $historyLeaveByDate = $historyLeaveByDate->filter(fn ($leave, $day) => $calendarWorkingDays->get($day, false));

        $recentRequests = $periodRequests->filter(fn ($leave) => ($leave->start_date ?? $leave->attendance_date)->toDateString() <= $periodEnd
            && ($leave->end_date ?? $leave->start_date ?? $leave->attendance_date)->toDateString() >= $periodStart);
        $approvedLeaveCount = $recentRequests->where('status', 'APPROVED')
            ->whereIn('request_type', AttendanceRequest::leaveRequestTypes())
            ->count();
        $cutiRequestCount   = $recentRequests->where('request_type', 'CUTI')->count();

        // ── LeaveType: cached for 60 min — rarely changes ────────────────────
        $leaveTypes = Cache::remember(
            'leave_types:active',
            3600,
            fn () => LeaveType::query()->where('active', true)->orderBy('name')->get(['code', 'name']),
        );

        $announcements = collect();
        $documents = collect();
        try {
            $announcements = Announcement::query()
                ->where('active', true)
                ->where(function ($query) use ($assignedOffice) {
                    $query->whereNull('office_id')
                        ->when($assignedOffice, fn ($officeQuery) => $officeQuery->orWhere('office_id', $assignedOffice->id));
                })
                ->latest('published_at')
                ->limit(3)
                ->get();
            if ($request->integer('announcement') > 0) {
                $targetAnnouncement = Announcement::query()->whereKey($request->integer('announcement'))->where('active', true)
                    ->where(fn ($query) => $query->whereNull('office_id')->orWhere('office_id', $request->user()->office_id))
                    ->first();
                if ($targetAnnouncement && ! $announcements->contains('id', $targetAnnouncement->id)) {
                    $announcements->push($targetAnnouncement);
                }
            }
            $documents = Document::query()
                ->where(function ($query) use ($assignedOffice) {
                    $query->whereNull('office_id')
                        ->when($assignedOffice, fn ($officeQuery) => $officeQuery->orWhere('office_id', $assignedOffice->id));
                })
                ->latest()
                ->limit(5)
                ->get();
        } catch (Throwable $error) {
            // The information module is optional until the admin migration is applied.
            report($error);
        }

        $notifications = collect();
        if (! $request->user()->isAdmin()) {
            $notifications = Notification::query()
                ->forUser($request->user()->id)
                ->latest()
                ->limit(30)
                ->get()
                ->map(fn ($n) => [
                    'kind'  => $n->kind,
                    'id'    => $n->source_id,
                    'notif_id' => $n->id,
                    'title' => $n->title,
                    'body'  => $n->body,
                    'at'    => $n->created_at,
                    'read'  => $n->read_at !== null,
                ]);
        }

        return view('employee.dashboard', [
            'state' => $this->attendance->state($request->user(), $date),
            'schedule' => $this->attendance->scheduleFor($date),
            'scheduleLabel' => $request->user()->isSecurityGuard() ? 'Fleksibel' : $this->attendance->scheduleLabelFor($date),
            'securityGuard' => $request->user()->isSecurityGuard(),
            'geofenceEnabled' => $this->attendance->geofenceEnabled(),
            'radius' => $assignedOffice?->radius_m ?: config('attendance.default_radius_m'),
            // Admin accounts do not use the employee attendance flow and do not need face enrollment.
            'faceEnrolled' => $request->user()->isAdmin() || ! $this->faces->enabled() || $this->faces->isEnrolled($request->user()),
            'faceRequired' => ! $request->user()->isAdmin() && $this->faces->enabled(),
            'faceMatchThreshold' => $this->faces->threshold(),
            'attendanceConfirmationEnabled' => \App\Models\Setting::get('attendance_confirmation_enabled', 'true') !== 'false',
            'officeName' => $assignedOffice?->office_name ?: ($request->user()->branch ?: 'Kantor belum dipetakan'),
            'history' => Attendance::query()
                ->visibleTo($request->user())
                ->whereBetween('attendance_date', [
                    $date->copy()->subDays(60)->toDateString(),
                    $date->toDateString(),
                ])
                ->orderByDesc('attendance_date')
                ->orderBy('action')
                ->get(),
            'requests' => $requests,
            'requestGroups' => $requestGroups,
            'historyLeaveByDate' => $historyLeaveByDate,
            'historyScheduleByDate' => $historyScheduleByDate,
            'calendarWorkingDays' => $calendarWorkingDays,
            'historyMonth' => $historyMonth->format('Y-m'),
            'historyMonthLabel' => $historyMonth->locale('id')->translatedFormat('F Y'),
            'monthlyHistory' => Attendance::query()->visibleTo($request->user())
                ->whereBetween('attendance_date', [$historyStart, $historyEnd])->orderByDesc('attendance_date')->get(),
            'approvedLeaveCount' => $approvedLeaveCount,
            'cutiRequestCount' => $cutiRequestCount,
            'announcements' => $announcements,
            'notifications' => $notifications,
            'unreadNotificationCount' => $notifications->where('read', false)->count(),
            'documents' => $documents,
            'leaveTypes' => $leaveTypes,
        ]);
    }

    public function readNotification(Request $request, string $kind, int $id): RedirectResponse
    {
        abort_if($request->user()->isAdmin(), 404);

        // The route parameter 'id' is the source_id (announcement/request PK).
        // Find the notification for this user and mark it read.
        $notification = Notification::query()
            ->forUser($request->user()->id)
            ->where('kind', $kind)
            ->where('source_id', $id)
            ->first();

        abort_unless($notification, 404);
        if ($kind === 'announcement') {
            $announcement = Announcement::whereKey($id)->where('active', true)
                ->where(fn ($query) => $query->whereNull('office_id')->orWhere('office_id', $request->user()->office_id))->first();
            abort_unless($announcement, 404);
        }
        $notification->markRead();

        $fragment = $kind === 'announcement' ? 'home' : 'requests';

        return redirect()->to(route('employee.dashboard', $kind === 'announcement' ? ['announcement' => $id] : []).'#'.$fragment);
    }

    public function downloadDocument(Request $request, Document $document)
    {
        abort_unless($document->office_id === null || (int) $document->office_id === (int) $request->user()->office_id, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download(
            $document->file_path,
            $document->original_name,
            ['Content-Type' => $document->mime_type ?: 'application/octet-stream'],
        );
    }

    public function record(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:CHECK_IN,CHECK_OUT'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'face_capture' => ['nullable', 'string', 'max:1200000'],
        ]);

        try {
            $attendance = $this->attendance->record(
                $request->user(),
                $validated['action'],
                (float) $validated['latitude'],
                (float) $validated['longitude'],
                isset($validated['accuracy_m']) ? (float) $validated['accuracy_m'] : null,
                $request->userAgent(),
                (string) ($validated['face_capture'] ?? ''),
            );
        } catch (Throwable $error) {
            return back()->withErrors(['attendance' => $error->getMessage()]);
        }

        $message = 'Absensi berhasil dicatat.';
        if ($attendance->face_score !== null) {
            $message .= sprintf(' Kecocokan wajah %.2f%%.', (float) $attendance->face_score);
        }

        return back()->with('success', $message);
    }

    public function faceStatus(Request $request): JsonResponse
    {
        return response()->json([
            'enabled' => $this->faces->enabled(),
            'enrolled' => $this->faces->isEnrolled($request->user()),
            'threshold' => $this->faces->threshold(),
            'model_version' => FaceRecognitionService::MODEL_VERSION,
            'engine_available' => $this->faces->engineAvailable(),
        ]);
    }

    public function verifyFace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'capture' => ['required', 'string', 'max:1200000'],
        ]);

        try {
            $result = $this->faces->verify($request->user(), $validated['capture'], false);
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'score' => $result['score'],
            'threshold' => $result['threshold'],
            'model_version' => $result['model_version'],
        ]);
    }

    public function enrollFace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'capture' => ['required', 'string', 'max:1200000'],
            'consent' => ['accepted'],
        ]);

        try {
            $profile = $this->faces->enroll(
                $request->user(),
                $validated['capture'],
                $request->boolean('consent'),
            );
        } catch (Throwable $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'enrolled' => true,
            'enrolled_at' => $profile->enrolled_at?->toIso8601String(),
        ], 201);
    }

    public function locationStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return response()->json($this->attendance->locationStatus(
            $request->user(),
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        ));
    }

    public function requestCorrection(Request $request): RedirectResponse
    {
        $serverToday = now(config('attendance.timezone'));
        $dateLimit = $serverToday->toDateString();
        $dateLimitLabel = $serverToday->format('d/m/Y');
        $notFuture = function ($attribute, $value, $fail) use ($dateLimit, $dateLimitLabel): void {
            // Canonical YYYY-MM-DD strings have the same ordering as calendar dates.
            // Compare only after date_format has passed; no generic date parser is needed.
            if ($value > $dateLimit) {
                $label = $attribute === 'attendance_date' ? 'Tanggal awal' : 'Tanggal akhir';
                $fail($label.' koreksi tidak boleh melebihi '.$dateLimitLabel.' (tanggal server, '.config('attendance.timezone').').');
            }
        };
        $validated = $request->validate([
            'attendance_date' => ['bail', 'required', 'date_format:Y-m-d', $notFuture],
            'end_date' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:attendance_date', $notFuture],
            'correction_action' => ['required', 'in:CHECK_IN,CHECK_OUT,BOTH'],
            'correction_time_in' => ['required_if:correction_action,CHECK_IN,BOTH', 'nullable', 'date_format:H:i'],
            'correction_time_out' => ['required_if:correction_action,CHECK_OUT,BOTH', 'nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.config('attendance.request_attachment_max_kb')],
        ], [
            'attendance_date.required' => 'Tanggal awal koreksi wajib diisi.',
            'attendance_date.date_format' => 'Tanggal awal koreksi tidak valid. Gunakan format tanggal yang tersedia.',
            'end_date.date_format' => 'Tanggal akhir koreksi tidak valid. Gunakan format tanggal yang tersedia.',
            'end_date.after_or_equal' => 'Tanggal akhir koreksi tidak boleh sebelum tanggal awal.',
            'correction_time_in.required_if' => 'Jam clock in wajib diisi untuk koreksi yang dipilih.',
            'correction_time_out.required_if' => 'Jam clock out wajib diisi untuk koreksi yang dipilih.',
            'correction_time_in.date_format' => 'Jam clock in harus menggunakan format HH:MM.',
            'correction_time_out.date_format' => 'Jam clock out harus menggunakan format HH:MM.',
        ]);
        $start = Carbon::parse($validated['attendance_date'], config('attendance.timezone'));
        $end = Carbon::parse($validated['end_date'] ?? $validated['attendance_date'], config('attendance.timezone'));
        if ($start->diffInDays($end) >= 31) {
            throw ValidationException::withMessages(['end_date' => 'Maksimal 31 tanggal dalam satu pengajuan koreksi.']);
        }
        $dates = [];
        $skipped = 0;
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            if (! $start->isSameDay($end) && ! $this->attendance->allowsRangeCorrectionOn($request->user(), $day)) {
                $skipped++;
                continue;
            }
            $dates[] = $day->toDateString();
        }
        if ($dates === []) {
            throw ValidationException::withMessages(['attendance_date' => 'Rentang koreksi tidak memiliki hari kerja. Hari libur otomatis dilewati.']);
        }
        $path = $request->file('attachment')?->store('attendance-requests');
        try {
            $count = DB::transaction(function () use ($request, $validated, $dates, $path): int {
                // Serialize submissions for one employee to prevent duplicate pending corrections.
                $request->user()->newQuery()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $actions = $validated['correction_action'] === 'BOTH'
                    ? ['CHECK_IN', 'CHECK_OUT', 'BOTH'] : [$validated['correction_action'], 'BOTH'];
                $conflict = AttendanceRequest::query()->where('employee_id', $request->user()->employee_id)
                    ->where('request_type', 'ATTENDANCE_ERROR')->where('status', 'PENDING')
                    ->whereIn('attendance_date', $dates)
                    ->whereIn('correction_action', $actions)->orderBy('attendance_date')->first();
                if ($conflict) {
                    throw ValidationException::withMessages(['attendance_date' => 'Koreksi untuk bagian absensi yang sama pada '.$conflict->attendance_date->format('d/m/Y').' masih menunggu persetujuan. Sesuaikan rentang atau edit pengajuan tersebut.']);
                }
                $count = 0;
                $batchId = (string) str()->uuid();
                $submittedAt = now(config('attendance.timezone'));
                foreach ($dates as $day) {
                    AttendanceRequest::create([
                        'request_id' => 'CORR-'.$batchId.'-'.$day,
                        'submitted_at' => $submittedAt,
                        'attendance_date' => $day,
                        'start_date' => $day,
                        'end_date' => $day,
                        'employee_id' => $request->user()->employee_id,
                        'employee_name' => $request->user()->name,
                        'department' => $request->user()->department,
                        'request_type' => 'ATTENDANCE_ERROR',
                        'correction_action' => $validated['correction_action'],
                        'correction_time_in' => in_array($validated['correction_action'], ['CHECK_IN', 'BOTH']) ? $validated['correction_time_in'] : null,
                        'correction_time_out' => in_array($validated['correction_action'], ['CHECK_OUT', 'BOTH']) ? $validated['correction_time_out'] : null,
                        'reason' => $validated['reason'],
                        'attachment_path' => $path,
                        'status' => 'PENDING',
                    ]);
                    $count++;
                }

                return $count;
            });
        } catch (Throwable $error) {
            if ($path) Storage::delete($path);
            throw $error;
        }

        return back()->with('success', $count.' pengajuan koreksi absensi dikirim untuk ditinjau admin per tanggal.'
            .($skipped > 0 ? ' '.$skipped.' hari libur dilewati.' : ''));
    }

    public function requestGeneral(Request $request): RedirectResponse
    {
        $allowedTypes = ['OVERNIGHT', 'KLAIM', 'LEMBUR'];
        try {
            $allowedTypes = array_values(array_unique(array_merge(
                $allowedTypes,
                LeaveType::query()->where('active', true)->pluck('code')->map(fn ($code) => strtoupper((string) $code))->all(),
            )));
        } catch (Throwable $error) {
            // Keep the existing request flow available while the optional
            // admin management tables are being migrated on first deploy.
            report($error);
        }
        $validated = $request->validate([
            'request_type' => ['required', Rule::in($allowedTypes)],
            'start_date' => ['required', 'date'],
            'end_date' => ['exclude_if:request_type,KLAIM', 'required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.config('attendance.request_attachment_max_kb')],
        ]);

        $start = Carbon::parse($validated['start_date'], config('attendance.timezone'));
        $isClaim = $validated['request_type'] === 'KLAIM';
        $end = $isClaim ? $start->copy() : Carbon::parse($validated['end_date'], config('attendance.timezone'));

        if ($validated['request_type'] === 'DINAS_LUAR') {
            $rangeError = AttendanceRequest::dinasLuarDateRangeError($start, $end);
            if ($rangeError !== null) {
                throw ValidationException::withMessages(['end_date' => $rangeError]);
            }
        }

        $period = $isClaim ? 'Tanggal transaksi: '.$start->format('d/m/Y') : ($start->isSameDay($end)
            ? 'Tanggal: '.$start->format('d/m/Y')
            : 'Periode: '.$start->format('d/m/Y').' s/d '.$end->format('d/m/Y'));
        $path = $request->file('attachment')?->store('attendance-requests');

        AttendanceRequest::create([
            'request_id' => (string) str()->uuid(),
            'submitted_at' => now(config('attendance.timezone')),
            'attendance_date' => $start->toDateString(),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'employee_id' => $request->user()->employee_id,
            'employee_name' => $request->user()->name,
            'department' => $request->user()->department,
            'request_type' => $validated['request_type'],
            'reason' => $period."\n\n".$validated['reason'],
            'attachment_path' => $path,
            'status' => 'PENDING',
        ]);

        return back()->with('success', 'Pengajuan berhasil dikirim untuk ditinjau admin.');
    }

    public function updateRequest(Request $request, AttendanceRequest $attendanceRequest): RedirectResponse
    {
        abort_unless((string) $attendanceRequest->employee_id === (string) $request->user()->employee_id, 403);
        if ($attendanceRequest->status !== 'PENDING') {
            return back()->withErrors(['request' => 'Pengajuan sudah ditinjau dan tidak dapat diedit.']);
        }
        $isCorrection = $attendanceRequest->request_type === 'ATTENDANCE_ERROR';
        $isClaim = $attendanceRequest->request_type === 'KLAIM';
        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => [$isCorrection || $isClaim ? 'nullable' : 'required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:2000'],
            'correction_action' => [$isCorrection ? 'required' : 'nullable', Rule::in(['CHECK_IN', 'CHECK_OUT', 'BOTH'])],
            'correction_time_in' => [$isCorrection && in_array($request->input('correction_action'), ['CHECK_IN', 'BOTH']) ? 'required' : 'nullable', 'date_format:H:i'],
            'correction_time_out' => [$isCorrection && in_array($request->input('correction_action'), ['CHECK_OUT', 'BOTH']) ? 'required' : 'nullable', 'date_format:H:i'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.config('attendance.request_attachment_max_kb')],
        ]);
        $start = Carbon::parse($validated['start_date'], config('attendance.timezone'));
        $end = $isCorrection || $isClaim ? $start->copy() : Carbon::parse($validated['end_date'], config('attendance.timezone'));
        if ($isCorrection && $start->toDateString() > now(config('attendance.timezone'))->toDateString()) {
            throw ValidationException::withMessages(['start_date' => 'Tanggal koreksi tidak boleh melebihi hari ini (WIB).']);
        }
        if ($attendanceRequest->request_type === 'DINAS_LUAR' && ($error = AttendanceRequest::dinasLuarDateRangeError($start, $end))) {
            throw ValidationException::withMessages(['end_date' => $error]);
        }
        $period = $isClaim ? 'Tanggal transaksi: '.$start->format('d/m/Y') : ($start->isSameDay($end)
            ? 'Tanggal: '.$start->format('d/m/Y')
            : 'Periode: '.$start->format('d/m/Y').' s/d '.$end->format('d/m/Y'));
        $values = [
            'attendance_date' => $start->toDateString(),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'reason' => $isCorrection ? $validated['reason'] : $period."\n\n".$validated['reason'],
        ];
        if ($isCorrection) {
            $values['correction_action'] = $validated['correction_action'];
            $values['correction_time_in'] = in_array($validated['correction_action'], ['CHECK_IN', 'BOTH']) ? $validated['correction_time_in'] : null;
            $values['correction_time_out'] = in_array($validated['correction_action'], ['CHECK_OUT', 'BOTH']) ? $validated['correction_time_out'] : null;
        }
        $path = $request->file('attachment')?->store('attendance-requests');
        if ($path) $values['attachment_path'] = $path;
        try {
            $updated = AttendanceRequest::whereKey($attendanceRequest->id)->where('status', 'PENDING')->update($values);
        } catch (Throwable $error) {
            if ($path) Storage::delete($path);
            throw $error;
        }
        if (! $updated) {
            if ($path) Storage::delete($path);
            return back()->withErrors(['request' => 'Pengajuan sudah ditinjau dan tidak dapat diedit.']);
        }
        if ($path && $attendanceRequest->attachment_path
            && ! AttendanceRequest::where('attachment_path', $attendanceRequest->attachment_path)->exists()) {
            Storage::delete($attendanceRequest->attachment_path);
        }

        return redirect()->to(route('employee.dashboard').'#requests')->with('success', 'Pengajuan berhasil diperbarui dan tetap menunggu persetujuan.');
    }

    private function requestDate(Request $request, string $key): ?Carbon
    {
        $value = trim($request->string($key)->toString());
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value, config('attendance.timezone'));
                if ($date instanceof Carbon && $date->format($format) === $value) {
                    return $date->startOfDay();
                }
            } catch (Throwable) {
                // Ignore malformed dashboard filters and keep the current day visible.
            }
        }

        return null;
    }
}
