# Ruang Hadir Laravel

Aplikasi Laravel 12 untuk absensi internal. Project ini memakai PHP `^8.3`, Laravel session authentication, database SQL, hash PIN, CSRF, rate limit login/absensi, geofence kantor, approval koreksi, dan importer Excel/CSV.

## Jalankan lokal

```bash
cd laravel
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan ruang:admin ADMIN-001
php artisan serve
```

PHP 8.5 di mesin pengembangan tetap kompatibel karena project meminta minimal PHP 8.3. Untuk produksi, gunakan PHP 8.3 atau versi patch terbaru dalam lini 8.3.

## Database

Default lokal memakai SQLite. Untuk MySQL, ubah `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ruang_hadir
DB_USERNAME=ruang_hadir
DB_PASSWORD=ganti_dengan_password_kuat
```

Gunakan user database khusus aplikasi dengan hak minimum pada database aplikasi. Jangan memakai akun root untuk deployment.

## Import spreadsheet

Buka **Dashboard admin → Import & Export Data**, pilih dataset, lalu unggah `.xlsx`, `.xls`, `.csv`, atau `.txt`.

- `Attendance`: membaca kolom `logged_at`, `date_key`, `employee_id`, `employee_name`, `department`, `action`, `note`, `latitude`, `longitude`, `accuracy_m`, `source`, `user_agent`, `attendance_status`.
- `Employees / Pegawai`: membaca `employee_id`, `name`, `department`, `branch`, `pin`, `active`.
- `BranchMap / penempatan pegawai`: memperbarui `employee_id`, `name`, dan `branch` pegawai.
- `OfficeLocations / kantor`: membaca `branch_code`, `branch_name`, `office_type`, `office_name`, `latitude`, `longitude`, `radius_m`, `active`.
- `GeofenceLogs / riwayat lokasi`: menyimpan lokasi, jarak, status radius, dan data perangkat.
- `OvernightRequests / pengajuan`: menyimpan pengajuan lintas hari, cuti, sakit, dinas luar, dan koreksi yang ada di sheet tersebut.
- `PinResetRequests`: menyimpan riwayat permintaan reset PIN.
- `Admins`: mengimpor akun admin. Hash PIN lama `sha256$...` dipertahankan sementara dan otomatis ditingkatkan ke hash Laravel saat berhasil login.
- `Config / pengaturan`: memperbarui tabel `settings`, termasuk `geofence_enabled` dan `geofence_radius_m`.

Untuk workbook `absen.xlsx`, urutan yang disarankan adalah `Employees`, `BranchMap`, `OfficeLocations`, `Attendance`, kemudian sheet riwayat lain bila diperlukan. Setiap dataset dipilih di dashboard admin dan dapat memakai file workbook yang sama.

Struktur SQL utama terdiri dari tabel `users`, `offices`, `branch_office_accesses`, `attendances`, `attendance_requests`, `geofence_logs`, `pin_reset_requests`, `settings`, dan `import_batches`. Migration Laravel adalah sumber struktur SQL yang dapat dijalankan di SQLite maupun MySQL.

Untuk phpMyAdmin, tersedia dump `database/schema/ruang_hadir.mysql.sql`. Setelah struktur dibuat, gunakan menu import pada dashboard untuk data workbook berikutnya.

Importer attendance bersifat idempotent. Kombinasi `tanggal + employee_id + action` adalah kunci unik. Jika data sumber `attendance-error-approved` sudah ada, data biasa tidak menimpanya. Baris yang sama diperbarui, bukan ditambahkan.

File export tanpa header seperti `attendance_import_clean.txt` juga dapat diimpor sebagai dataset Attendance. Untuk workbook dengan beberapa sheet, sistem memilih sheet yang namanya paling sesuai. Nama sheet dapat diisi manual bila diperlukan.

## Pembersihan riwayat import

Riwayat proses import berhasil disimpan 90 hari setelah selesai. Riwayat yang
memiliki error disimpan 180 hari setelah selesai. Proses yang terhenti dibersihkan
setelah 180 hari tanpa aktivitas. Command hanya menghapus baris `import_batches`;
data absensi, pengajuan, pegawai, dan lokasi tetap tersimpan.

Jadwal pembersihan berjalan setiap hari pukul 02.15 Asia/Jakarta. Pastikan
scheduler Laravel sudah dipanggil setiap menit oleh cron server. Jika sudah ada
cron `schedule:run` untuk aplikasi ini, gunakan cron tersebut tanpa menambah duplikat.

Contoh cron aaPanel untuk folder deployment dan PHP 8.4:

```cron
* * * * * cd /www/wwwroot/ruanghadir.bkkjateng.co.id && /www/server/php/84/bin/php artisan schedule:run >> /dev/null 2>&1
```

Untuk memeriksa calon riwayat yang akan dibersihkan tanpa menghapusnya:

```bash
php artisan imports:prune --dry-run
php artisan schedule:list
```

Tidak diperlukan migration untuk fitur pembersihan riwayat.

## Perilaku absensi

- Clock in dan clock out dapat dilakukan kapan saja pada tanggal berjalan.
- Clock out tidak mensyaratkan clock in, sehingga shift malam tetap dapat dicatat.
- Jika radius aktif, sistem menggunakan radius kantor. Default 100 meter.
- Jika radius nonaktif, lokasi tetap dicatat dengan status `RADIUS_DISABLED` untuk sampling koordinat.
- Persetujuan koreksi menggunakan source `attendance-error-approved` dan memperbarui attendance dengan kunci yang sama.
- Persetujuan koreksi clock out tanpa clock in membuat clock in default 07:45, lalu mengisi clock out.

## Verifikasi

```bash
php artisan migrate:fresh
php artisan test
php artisan route:list
```

Jangan jalankan `migrate:fresh` pada database produksi karena menghapus tabel aplikasi.
