<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) return redirect()->route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard');

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'employee_id' => ['required', 'string', 'max:80'],
            'pin' => ['required', 'string', 'min:4', 'max:128'],
            'login_type' => ['nullable', 'in:employee,admin'],
        ]);

        $employeeId = strtoupper(trim($credentials['employee_id']));

        $user = \App\Models\User::query()
            ->where('employee_id', $employeeId)
            ->where('active', true)
            ->first();

        $valid = $user && (
            Hash::check($credentials['pin'], $user->password)
            || $this->verifyLegacyPin($user->legacy_pin_hash, $credentials['pin'])
        );

        if (!$valid) {
            return back()->withErrors(['employee_id' => 'ID pegawai atau PIN tidak sesuai.'])->onlyInput('employee_id');
        }

        if ($user->legacy_pin_hash) {
            $user->password = Hash::make($credentials['pin']);
            $user->legacy_pin_hash = null;
            $user->save();
        }

        Auth::login($user, $request->boolean('remember'));

        $loginType = $credentials['login_type'] ?? 'employee';
        if (($loginType === 'admin' && !Auth::user()->isAdmin()) || ($loginType === 'employee' && Auth::user()->isAdmin())) {
            Auth::logout();

            return back()->withErrors(['employee_id' => 'Jenis akun tidak sesuai dengan pilihan login.'])->onlyInput('employee_id');
        }

        $request->session()->regenerate();

        return redirect()->intended(route(Auth::user()->isAdmin() ? 'admin.dashboard' : 'employee.dashboard'));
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
