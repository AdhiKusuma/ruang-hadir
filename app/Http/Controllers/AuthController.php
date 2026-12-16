<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Services\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function create(): View|RedirectResponse|Response
    {
        if (Auth::check()) {
            return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');
        }

        return response()
            ->view('auth.login', ['supportContacts' => $this->supportContacts()])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    public function identify(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'employee_id' => ['required', 'string', 'max:80'],
        ]);

        $employeeId = strtoupper(trim($payload['employee_id']));
        if (mb_strlen($employeeId) < 3) {
            return response()->json(['status' => 'pending']);
        }

        $user = $this->findActiveUser($employeeId, ['role']);

        if (! $user) {
            return response()->json([
                'status' => 'unverified',
                'label' => 'Akun belum terverifikasi',
            ]);
        }

        $role = $user->isAdmin() ? 'admin' : 'employee';

        return response()->json([
            'status' => 'recognized',
            'role' => $role,
            'label' => $role === 'admin' ? 'Masuk sebagai Administrator' : 'Masuk sebagai Pegawai',
        ]);
    }

    public function confirmation(): View|RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $now = now(config('attendance.timezone'));
        $hour = (int) $now->format('G');
        $greeting = $hour < 11 ? 'Selamat pagi.' : ($hour < 15 ? 'Selamat siang.' : ($hour < 18 ? 'Selamat sore.' : 'Selamat malam.'));
        $twoFactorPending = Auth::user()->isAdmin() && request()->session()->get('admin_2fa_pending') === true;

        if (! $twoFactorPending && Setting::get('login_confirmation_enabled', 'true') === 'false') {
            return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');
        }

        return view('auth.confirmation', [
            'greeting' => $greeting,
            'sessionTime' => $now->format('H.i'),
            'twoFactorPending' => $twoFactorPending,
            'demoCode' => $twoFactorPending && app()->environment('local') ? config('auth.admin_2fa_code') : null,
            'supportContacts' => $this->supportContacts(),
        ]);
    }

    public function verifyConfirmation(Request $request): RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }
        if (! Auth::user()->isAdmin() || $request->session()->get('admin_2fa_pending') !== true) {
            return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');
        }

        $digits = array_map('strval', (array) $request->input('otp', []));
        $code = implode('', array_slice($digits, 0, 6));
        if (! preg_match('/^\d{6}$/', $code)) {
            return back()->withErrors(['otp' => 'Lengkapi 6 digit kode.'])->withInput();
        }

        $expected = (string) $request->session()->get('admin_2fa_code', config('auth.admin_2fa_code'));
        if ($expected === '' || ! hash_equals($expected, $code)) {
            return back()->withErrors(['otp' => 'Kode tidak cocok. Coba lagi.'])->withInput();
        }

        $request->session()->forget(['admin_2fa_pending', 'admin_2fa_code']);
        $request->session()->regenerate();

        return redirect()->route($this->postLoginRoute($request));
    }

    public function resendConfirmationCode(Request $request): RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }
        if (! Auth::user()->isAdmin() || $request->session()->get('admin_2fa_pending') !== true) {
            return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');
        }

        $request->session()->put('admin_2fa_code', config('auth.admin_2fa_code'));

        return back()->with('two_factor_status', 'Kode verifikasi sudah dikirim ulang.');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'employee_id' => ['required', 'string', 'max:80'],
            'pin' => ['required', 'string', 'min:4', 'max:128'],
            'login_type' => ['nullable', 'in:employee,admin'],
        ]);

        $employeeId = strtoupper(trim($credentials['employee_id']));
        $loginType = $credentials['login_type'] ?? 'employee';
        $user = $this->findActiveUser($employeeId);

        $valid = $user && (
            Hash::check($credentials['pin'], $user->password)
            || $this->verifyLegacyPin($user->legacy_pin_hash, $credentials['pin'])
        );

        if (! $user) {
            return redirect()->route('login')
                ->withErrors(['employee_id' => 'ID pegawai atau PIN tidak sesuai.'])
                ->withInput(['employee_id' => $credentials['employee_id'], 'login_type' => $loginType]);
        }

        if (! $valid) {
            return redirect()->route('login', [
                'step' => 'password',
                'employee_id' => $employeeId,
                'login_type' => $loginType,
            ])
                ->withErrors(['pin' => 'PIN tidak sesuai. Silakan coba lagi.'])
                ->withInput(['employee_id' => $employeeId, 'login_type' => $loginType]);
        }

        if ($user->legacy_pin_hash) {
            $user->password = Hash::make($credentials['pin']);
            $user->legacy_pin_hash = null;
            $user->save();
        }

        Auth::login($user, $request->boolean('remember'));

        if (($loginType === 'admin' && ! Auth::user()->isAdmin()) || ($loginType === 'employee' && Auth::user()->isAdmin())) {
            Auth::logout();

            return redirect()->route('login', [
                'step' => 'password',
                'employee_id' => $employeeId,
                'login_type' => $loginType,
            ])
                ->withErrors(['pin' => 'Jenis akun tidak sesuai dengan pilihan login.'])
                ->withInput(['employee_id' => $employeeId, 'login_type' => $loginType]);
        }

        $request->session()->regenerate();
        $request->session()->put('login_started_at', now()->timestamp);
        $this->beginAdminTwoFactor($request);

        return redirect()->route($this->postLoginRoute($request));
    }

    public function passkeyLoginOptions(Request $request, PasskeyService $passkeys): JsonResponse
    {
        return response()->json($passkeys->loginOptions($request));
    }

    public function passkeyLogin(Request $request, PasskeyService $passkeys): JsonResponse
    {
        $payload = $request->validate([
            'id' => ['required', 'string'],
            'clientDataJSON' => ['required', 'string'],
            'authenticatorData' => ['required', 'string'],
            'signature' => ['required', 'string'],
            'userHandle' => ['nullable', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $user = $passkeys->login($request, $payload);
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        $request->session()->put('login_started_at', now()->timestamp);
        $this->beginAdminTwoFactor($request);

        return response()->json([
            'success' => true,
            'redirect' => route($this->postLoginRoute($request)),
        ]);
    }

    public function passkeyRegistrationOptions(Request $request, PasskeyService $passkeys): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($passkeys->registrationOptions($request, $request->user()));
    }

    public function passkeyRegistration(Request $request, PasskeyService $passkeys): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        $payload = $request->validate([
            'clientDataJSON' => ['required', 'string'],
            'attestationObject' => ['required', 'string'],
        ]);

        $passkeys->register($request, $request->user(), $payload);

        return response()->json(['success' => true]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function verifyLegacyPin(?string $stored, string $candidate): bool
    {
        $stored = trim((string) $stored);
        if (! str_starts_with($stored, 'sha256$')) {
            return false;
        }
        $parts = explode('$', $stored, 3);
        if (count($parts) !== 3 || $parts[1] === '' || $parts[2] === '') {
            return false;
        }

        $digest = base64_encode(hash('sha256', $parts[1].':'.$candidate, true));

        return hash_equals($parts[2], $digest);
    }

    /**
     * Employee IDs are identifiers, so entering them with different casing
     * must still resolve to the same active account on every database driver.
     */
    private function findActiveUser(string $employeeId, array $columns = ['*']): ?User
    {
        return User::query()
            ->where('active', true)
            ->whereRaw('LOWER(employee_id) = ?', [mb_strtolower($employeeId, 'UTF-8')])
            ->first($columns);
    }

    private function postLoginRoute(Request $request): string
    {
        if ($request->session()->get('admin_2fa_pending') === true
            || Setting::get('login_confirmation_enabled', 'true') !== 'false') {
            return 'login.confirmation';
        }

        return Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard';
    }

    private function beginAdminTwoFactor(Request $request): void
    {
        if (Auth::user()?->isAdmin()) {
            $request->session()->put([
                'admin_2fa_pending' => true,
                'admin_2fa_code' => config('auth.admin_2fa_code'),
            ]);
        } else {
            $request->session()->forget(['admin_2fa_pending', 'admin_2fa_code']);
        }
    }

    private function supportContacts(): array
    {
        $value = Setting::get('support_contacts');
        $contacts = is_string($value) ? json_decode($value, true) : null;

        return is_array($contacts)
            ? array_values(array_filter($contacts, static fn ($contact) => is_array($contact) && ! empty($contact['name']) && ! empty($contact['phone'])))
            : [];
    }
}
