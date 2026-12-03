<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use App\Services\PasskeyService;

class AuthController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');

        return view('auth.login');
    }

    public function confirmation(): View|RedirectResponse
    {
        if (!Auth::check()) return redirect()->route('login');

        $now = now(config('attendance.timezone'));
        $hour = (int) $now->format('G');
        $greeting = $hour < 11 ? 'Selamat pagi.' : ($hour < 15 ? 'Selamat siang.' : ($hour < 18 ? 'Selamat sore.' : 'Selamat malam.'));

        return view('auth.confirmation', [
            'greeting' => $greeting,
            'sessionTime' => $now->format('H.i'),
        ]);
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

        $user = \App\Models\User::query()
            ->where('employee_id', $employeeId)
            ->where('active', true)
            ->first();

        $valid = $user && (
            Hash::check($credentials['pin'], $user->password)
            || $this->verifyLegacyPin($user->legacy_pin_hash, $credentials['pin'])
        );

        if (!$user) {
            return redirect()->route('login')
                ->withErrors(['employee_id' => 'ID pegawai atau PIN tidak sesuai.'])
                ->withInput(['employee_id' => $credentials['employee_id'], 'login_type' => $loginType]);
        }

        if (!$valid) {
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

        if (($loginType === 'admin' && !Auth::user()->isAdmin()) || ($loginType === 'employee' && Auth::user()->isAdmin())) {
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

        return redirect()->route('login.confirmation');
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

        return response()->json([
            'success' => true,
            'redirect' => route('login.confirmation'),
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
        if (!str_starts_with($stored, 'sha256$')) return false;
        $parts = explode('$', $stored, 3);
        if (count($parts) !== 3 || $parts[1] === '' || $parts[2] === '') return false;

        $digest = base64_encode(hash('sha256', $parts[1] . ':' . $candidate, true));
        return hash_equals($parts[2], $digest);
    }
}
