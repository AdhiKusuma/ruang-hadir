<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

class FacePhotoMatcher
{
    public const DETECTOR_MODEL = 'face_detection_yunet_2023mar.onnx';
    public const RECOGNITION_MODEL = 'face_recognition_sface_2021dec.onnx';

    public function available(): bool
    {
        $models = $this->modelsPath();
        $python = trim((string) config('attendance.face_python'));

        return $python !== ''
            && is_file(base_path('app/Services/match_face_photo.py'))
            && is_file($models . DIRECTORY_SEPARATOR . self::DETECTOR_MODEL)
            && is_file($models . DIRECTORY_SEPARATOR . self::RECOGNITION_MODEL);
    }

    public function normalizeCapture(string $capture): string
    {
        $capture = trim($capture);
        if (str_starts_with($capture, 'data:')) {
            if (!preg_match('/^data:image\/(?:jpeg|jpg|png);base64,(.+)$/s', $capture, $matches)) {
                throw new RuntimeException('Format foto wajah tidak valid. Gunakan kamera perangkat.');
            }
            $capture = $matches[1];
        }

        $binary = base64_decode($capture, true);
        $maxBytes = max(100_000, (int) config('attendance.face_capture_max_bytes', 1_200_000));
        if ($binary === false || strlen($binary) < 100 || strlen($binary) > $maxBytes) {
            throw new RuntimeException('Foto wajah tidak valid atau terlalu besar. Silakan ambil ulang.');
        }

        if (function_exists('getimagesizefromstring') && @getimagesizefromstring($binary) === false) {
            throw new RuntimeException('Foto wajah tidak dapat dibaca. Pastikan kamera menangkap wajah dengan jelas.');
        }

        return $capture;
    }

    public function validate(string $capture): void
    {
        $result = $this->run([
            'mode' => 'validate',
            'capture' => $capture,
        ]);

        if (($result['invalid'] ?? null) === 'capture') {
            throw new RuntimeException('Pastikan satu wajah terlihat jelas di dalam bingkai, lalu ambil ulang sampel.');
        }

        if (($result['valid'] ?? false) !== true) {
            throw new RuntimeException('Foto wajah belum memenuhi kualitas minimum. Pastikan wajah cukup dekat dan pencahayaan baik.');
        }
    }

    /**
     * Compare a registered reference photo with the current camera capture.
     * The returned score is a percentage for the application UI.
     *
     * @return array{score: float, raw_score: float, model_version: string}
     */
    public function match(string $reference, string $capture): array
    {
        $result = $this->run([
            'mode' => 'match',
            'reference' => $reference,
            'capture' => $capture,
        ]);

        if (($result['invalid'] ?? null) === 'reference') {
            throw new RuntimeException('Foto referensi wajah tidak dapat dibaca. Daftarkan ulang wajah Anda.');
        }

        if (($result['invalid'] ?? null) === 'capture') {
            throw new RuntimeException('Pastikan satu wajah terlihat jelas di dalam bingkai, lalu coba lagi.');
        }

        $rawScore = $result['score'] ?? null;
        if ((!is_float($rawScore) && !is_int($rawScore)) || !is_finite((float) $rawScore)) {
            throw new RuntimeException('Mesin pencocokan wajah tidak menghasilkan skor yang valid.');
        }

        return [
            'score' => round(max(0, min(1, (float) $rawScore)) * 100, 2),
            'raw_score' => (float) $rawScore,
            'model_version' => 'opencv-yunet-sface',
        ];
    }

    private function run(array $payload): array
    {
        if (!$this->available()) {
            throw new RuntimeException('Mesin verifikasi wajah belum siap. Pastikan Python, OpenCV, dan model YuNet/SFace sudah dikonfigurasi.');
        }

        $process = new Process([
            (string) config('attendance.face_python'),
            base_path('app/Services/match_face_photo.py'),
            $this->modelsPath(),
        ]);
        $process->setTimeout(max(5, (int) config('attendance.face_process_timeout', 15)));
        $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));

        try {
            $process->run();
        } catch (\Throwable $error) {
            throw new RuntimeException('Mesin verifikasi wajah tidak dapat dijalankan. Periksa konfigurasi Python/OpenCV.', 0, $error);
        }

        if (!$process->isSuccessful()) {
            throw new RuntimeException('Mesin verifikasi wajah gagal memproses foto. Periksa instalasi model YuNet/SFace.');
        }

        $result = json_decode(trim($process->getOutput()), true);
        if (!is_array($result)) {
            throw new RuntimeException('Respons mesin verifikasi wajah tidak valid.');
        }

        return $result;
    }

    private function modelsPath(): string
    {
        return rtrim((string) config('attendance.face_models_path'), DIRECTORY_SEPARATOR);
    }
}
