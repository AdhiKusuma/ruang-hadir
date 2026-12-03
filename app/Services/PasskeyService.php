<?php

namespace App\Services;

use App\Models\PasskeyCredential;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use lbuchs\WebAuthn\WebAuthn;

class PasskeyService
{
    public function registrationOptions(Request $request, User $user): object
    {
        $webAuthn = $this->client($request);
        $userHandle = $this->userHandle($user);
        $excluded = $user->passkeys->map(fn (PasskeyCredential $credential) => $this->decode($credential->credential_id))->all();
        $options = $webAuthn->getCreateArgs(
            $userHandle,
            (string) $user->employee_id,
            (string) $user->name,
            config('passkey.timeout'),
            true,
            true,
            false,
            $excluded,
        );

        $request->session()->put('passkey.registration', [
            'user_id' => $user->id,
            'challenge' => $webAuthn->getChallenge()->getBinaryString(),
        ]);

        return $options;
    }

    public function register(Request $request, User $user, array $payload): PasskeyCredential
    {
        $state = $request->session()->pull('passkey.registration');
        if (!is_array($state) || (int) ($state['user_id'] ?? 0) !== (int) $user->id || empty($state['challenge'])) {
            throw ValidationException::withMessages(['passkey' => 'Sesi pendaftaran Passkey sudah kedaluwarsa. Ulangi pendaftarannya.']);
        }

        try {
            $webAuthn = $this->client($request);
            $data = $webAuthn->processCreate(
                $this->decodeRequired($payload, 'clientDataJSON'),
                $this->decodeRequired($payload, 'attestationObject'),
                $state['challenge'],
                true,
                true,
                false,
                false,
            );
        } catch (\Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['passkey' => 'Passkey tidak dapat diverifikasi. Pastikan permintaan berasal dari perangkat dan alamat situs yang sama.']);
        }

        $credentialId = $this->encode($data->credentialId);
        if (PasskeyCredential::query()->where('credential_id', $credentialId)->exists()) {
            throw ValidationException::withMessages(['passkey' => 'Deze Passkey is al geregistreerd.']);
        }

        return $user->passkeys()->create([
            'credential_id' => $credentialId,
            'public_key' => $data->credentialPublicKey,
            'user_handle' => $this->encode($this->userHandle($user)),
            'signature_counter' => (int) ($data->signatureCounter ?? 0),
            'name' => Str::limit((string) $request->userAgent(), 120, ''),
        ]);
    }

    public function loginOptions(Request $request): object
    {
        $webAuthn = $this->client($request);
        $options = $webAuthn->getGetArgs([], config('passkey.timeout'), true, true, true, true, true, true);

        $request->session()->put('passkey.login', [
            'challenge' => $webAuthn->getChallenge()->getBinaryString(),
        ]);

        return $options;
    }

    public function login(Request $request, array $payload): User
    {
        $state = $request->session()->pull('passkey.login');
        if (!is_array($state) || empty($state['challenge'])) {
            throw ValidationException::withMessages(['passkey' => 'Sesi Passkey sudah kedaluwarsa. Silakan coba lagi.']);
        }

        $credentialId = $this->decodeRequired($payload, 'id');
        $credential = PasskeyCredential::query()->where('credential_id', $this->encode($credentialId))->first();
        if (!$credential || !$credential->user || !$credential->user->active) {
            throw ValidationException::withMessages(['passkey' => 'Passkey belum terdaftar atau akun sudah tidak aktif.']);
        }

        $userHandle = $this->decodeOptional($payload['userHandle'] ?? null);
        if ($userHandle !== null && !hash_equals($this->decode($credential->user_handle), $userHandle)) {
            throw ValidationException::withMessages(['passkey' => 'Passkey tidak cocok dengan akun ini.']);
        }

        try {
            $webAuthn = $this->client($request);
            $webAuthn->processGet(
                $this->decodeRequired($payload, 'clientDataJSON'),
                $this->decodeRequired($payload, 'authenticatorData'),
                $this->decodeRequired($payload, 'signature'),
                $credential->public_key,
                $state['challenge'],
                null,
                true,
                true,
            );
        } catch (\Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['passkey' => 'Verifikasi Passkey gagal. Coba ulangi dan pastikan domain aplikasi tidak berubah.']);
        }

        $counter = $webAuthn->getSignatureCounter();
        if (is_int($counter) && $counter > $credential->signature_counter) {
            $credential->update(['signature_counter' => $counter]);
        }

        return $credential->user;
    }

    private function client(Request $request): WebAuthn
    {
        $rpId = config('passkey.rp_id') ?: $request->getHost();
        if ($rpId === '') {
            $rpId = 'localhost';
        }

        // Accept the attestation formats used by platform authenticators
        // (Touch ID, Windows Hello, Android, etc.). We do not require a
        // certificate chain here because the credential is still verified by
        // its public key and the RP ID/challenge checks.
        return new WebAuthn(config('passkey.rp_name'), $rpId);
    }

    private function userHandle(User $user): string
    {
        return hash('sha256', 'ruang-hadir:passkey-user:' . $user->getKey(), true);
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function decode(string $encoded): string
    {
        $padding = strlen($encoded) % 4;
        if ($padding !== 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid base64url value.');
        }

        return $decoded;
    }

    private function decodeRequired(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw ValidationException::withMessages(['passkey' => 'Data Passkey tidak lengkap.']);
        }

        try {
            return $this->decode($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['passkey' => 'Data Passkey tidak valid.']);
        }
    }

    private function decodeOptional(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $this->decode($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['passkey' => 'Data Passkey tidak valid.']);
        }
    }
}
