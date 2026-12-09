<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordAdminAudit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->user()?->isAdmin() && in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) && $response->getStatusCode() < 400) {
            try {
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => strtolower($request->method()),
                    'route_name' => $request->route()?->getName(),
                    'description' => $this->description($request),
                    'metadata' => [
                        'path' => $request->path(),
                        'input_keys' => array_keys($request->except(['_token', 'password', 'password_confirmation', 'face_capture', 'capture'])),
                        'status' => $response->getStatusCode(),
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return $response;
    }

    private function description(Request $request): string
    {
        $labels = [
            'admin.geofence.toggle' => 'Mengubah status radius absensi',
            'admin.employees.reset-attendance' => 'Mereset riwayat absensi pegawai',
            'admin.employees.face.delete' => 'Menghapus data wajah pegawai',
            'admin.assignments.office' => 'Mengubah penempatan kantor pegawai',
            'admin.requests.approve' => 'Menyetujui pengajuan pegawai',
            'admin.requests.reject' => 'Menolak pengajuan pegawai',
            'admin.users.toggle' => 'Mengubah status akun pengguna',
            'admin.users.store' => 'Menambahkan akun admin',
            'admin.users.update' => 'Mengubah data akun pengguna',
            'admin.users.delete' => 'Menghapus akun pengguna',
            'admin.users.password' => 'Mengubah PIN akun pengguna',
            'admin.settings.update' => 'Mengubah pengaturan aplikasi',
            'admin.schedules.store' => 'Mengubah jadwal kerja',
            'admin.holidays.store' => 'Menambahkan hari libur',
            'admin.holidays.delete' => 'Menghapus hari libur',
            'admin.leave-types.store' => 'Menambahkan jenis cuti',
            'admin.leave-types.update' => 'Mengubah jenis cuti',
            'admin.leave-types.status' => 'Mengubah status jenis cuti',
            'admin.leave-types.delete' => 'Menghapus jenis cuti',
            'admin.documents.store' => 'Mengunggah dokumen admin',
            'admin.announcements.store' => 'Menerbitkan pengumuman',
        ];

        return $labels[$request->route()?->getName()] ?? 'Menjalankan aksi admin';
    }
}
