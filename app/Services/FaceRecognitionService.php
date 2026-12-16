<?php

namespace App\Services;

use App\Models\FaceProfile;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class FaceRecognitionService
{
    public const MODEL_VERSION = 'opencv-yunet-sface';

    public const MINIMUM_MATCH_THRESHOLD = 50.0;

    public function __construct(private readonly FacePhotoMatcher $matcher) {}

    public function enabled(): bool
    {
        return Setting::get('face_recognition_enabled', 'true') !== 'false';
    }

    public function threshold(): float
    {
        // Setting::get() is backed by a 1-hour cache; avoids a DB round-trip per absensi.
        $configured = Setting::get('face_match_threshold');

        return max(
            self::MINIMUM_MATCH_THRESHOLD,
            (float) ($configured ?? config('attendance.face_match_threshold', self::MINIMUM_MATCH_THRESHOLD)),
        );
    }

    public function isEnrolled(User $user): bool
    {
        $profile = $user->faceProfile;

        return $profile !== null && $this->hasReferencePhoto($profile);
    }

    public function enroll(User $user, string $capture, bool $consent): FaceProfile
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Verifikasi wajah sedang dinonaktifkan.');
        }
        if ($user->isAdmin()) {
            throw new RuntimeException('Pendaftaran wajah hanya tersedia untuk akun pegawai.');
        }

        if (! $consent) {
            throw new RuntimeException('Persetujuan pendaftaran wajah wajib diberikan.');
        }

        $existing = $user->faceProfile;
        if ($existing && $this->hasReferencePhoto($existing)) {
            throw new RuntimeException('Wajah akun ini sudah terdaftar.');
        }

        $capture = $this->matcher->normalizeCapture($capture);
        $this->matcher->validate($capture);

        $now = Carbon::now(config('attendance.timezone'));
        $path = 'face-registrations/'.Str::uuid().'.enc';
        $stored = false;

        try {
            $stored = Storage::disk('local')->put(
                $path,
                Crypt::encryptString($capture),
            );

            if (! $stored) {
                throw new RuntimeException('Foto referensi wajah tidak dapat disimpan.');
            }

            $profile = FaceProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    // Retain the old descriptor only for backwards compatibility.
                    // All new verification uses the encrypted reference photo.
                    'embedding' => $existing?->embedding ?? [],
                    'reference_photo_path' => $path,
                    'model_version' => self::MODEL_VERSION,
                    'consent_at' => $now,
                    'enrolled_at' => $now,
                    'last_verified_at' => null,
                    'last_match_score' => null,
                    'verification_count' => 0,
                ],
            );
        } catch (\Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return $profile;
    }

    /**
     * Match the current camera photo against the encrypted server-side photo.
     * The client never sends a face descriptor or a trusted score.
     */
    public function verify(User $user, string $capture, bool $recordVerification = true): array
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Verifikasi wajah sedang dinonaktifkan.');
        }
        $profile = $user->faceProfile;
        if (! $profile || ! $this->hasReferencePhoto($profile)) {
            throw new RuntimeException('Wajah belum terdaftar. Daftarkan wajah terlebih dahulu sebelum absen.');
        }

        $capture = $this->matcher->normalizeCapture($capture);
        $reference = $this->readReferencePhoto($profile);
        $match = $this->matcher->match($reference, $capture);
        $threshold = $this->threshold();

        if ($match['score'] < $threshold) {
            throw new RuntimeException(sprintf(
                'Wajah tidak cocok. Skor kecocokan %.2f%%, minimal %.0f%%.',
                $match['score'],
                $threshold,
            ));
        }

        if ($recordVerification) {
            $profile->forceFill([
                'last_verified_at' => Carbon::now(config('attendance.timezone')),
                'last_match_score' => $match['score'],
                'verification_count' => ((int) $profile->verification_count) + 1,
                'model_version' => $match['model_version'],
            ])->save();
        }

        return [
            'score' => $match['score'],
            'threshold' => $threshold,
            'raw_score' => $match['raw_score'],
            'model_version' => $match['model_version'],
        ];
    }

    public function engineAvailable(): bool
    {
        return $this->matcher->available();
    }

    private function hasReferencePhoto(FaceProfile $profile): bool
    {
        return is_string($profile->reference_photo_path)
            && $profile->reference_photo_path !== ''
            && Storage::disk('local')->exists($profile->reference_photo_path);
    }

    private function readReferencePhoto(FaceProfile $profile): string
    {
        try {
            $encrypted = Storage::disk('local')->get($profile->reference_photo_path);
            $reference = Crypt::decryptString($encrypted);
        } catch (\Throwable $error) {
            throw new RuntimeException('Foto referensi wajah tidak dapat dibaca. Daftarkan ulang wajah Anda.', 0, $error);
        }

        return $this->matcher->normalizeCapture($reference);
    }
}
