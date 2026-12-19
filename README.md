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

## Sinkronisasi penempatan dari SIMPEG

Koneksi SIMPEG dipakai untuk membaca `tb_jabatan` (`id_peg`, `status_jab`,
`unit_kerja`, `tmt_jabatan`). Hak SELECT cukup. Struktur lokal yang sama dapat
dipakai untuk pengujian; sinkronisasi di server membaca data dari koneksi server.
Jangan menerapkan data lokal yang belum diperbarui ke database produksi.

Atur `.env` Ruang Hadir di server dengan kredensial yang sudah tersedia:

```dotenv
SIMPEG_DB_HOST=127.0.0.1
SIMPEG_DB_PORT=3306
SIMPEG_DB_DATABASE=dev_simpeg
SIMPEG_DB_USERNAME=dev_simpeg
SIMPEG_DB_PASSWORD="isi_password_database"
SIMPEG_DB_SOCKET=
SIMPEG_SYNC_OFFICES_ENABLED=false
```

Setelah kode fitur ini terpasang di server, jalankan pratinjau:

```bash
cd /www/wwwroot/ruanghadir.bkkjateng.co.id
runuser -u www -- /www/server/php/84/bin/php artisan migrate --force
runuser -u www -- /www/server/php/84/bin/php artisan config:clear
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:sync-offices
```

Pratinjau menampilkan ID/nama pegawai, kantor lama, kantor baru, kode kantor,
dan lokasi izin baru. Terapkan semua atau satu pegawai:

```bash
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:sync-offices --apply
# Alternatif untuk satu pegawai, ganti NIP dengan ID pegawai sebenarnya:
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:sync-offices --employee=NIP
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:sync-offices --employee=NIP --apply
```

Penempatan menggunakan jabatan aktif dengan TMT terbaru yang sudah berlaku
pada tanggal berjalan di zona waktu absensi. Status `Atif` lama juga diterima.
TMT kosong/`0000-00-00` dianggap referensi lama dan kalah dari TMT yang terisi.
Jabatan masa depan tidak diterapkan lebih awal. Konflik kantor pada TMT terbaru,
tanggal tidak valid, kode kantor tidak ditemukan/ganda/nonaktif, atau cabang
induk tanpa titik aktif akan dilaporkan dan dilewati.

Kode `unit_kerja` dicocokkan ke `offices.office_code`; ID angka kantor tetap
menggunakan database Ruang Hadir di server. Hanya akun pegawai yang sudah ada
yang diperbarui. Saat kantor utama berubah, hanya lokasi otomatis SIMPEG yang
diganti kantor baru dan cabang induk aktifnya untuk kantor kas. Pilihan lokasi
manual admin tetap dipertahankan, termasuk saat mutasi. Penanda
`employee_office_accesses.simpeg_managed` membedakan kedua sumber tersebut;
pilihan yang sudah ada diperlakukan sebagai manual. Penyimpanan lokasi melalui
menu Pegawai menjadikannya pilihan manual. PIN, data wajah, koordinat kantor,
riwayat absensi, dan pengajuan tidak diperbarui oleh sinkronisasi. Setiap
perubahan dicatat di `audit_logs`; rekap untuk hari berjalan diperbarui.

Pegawai yang kantor utamanya Kantor Pusat (`000000`), KC. Utama (`001000`),
atau Kantor Imam Bonjol (`000005`) otomatis diizinkan absen di ketiga titik
aktif tersebut. Radius tiap titik tetap berlaku. Kantor utama mengikuti
penempatan masing-masing. Sinkronisasi melengkapi ketiga lokasi walaupun
kantor utama tidak berubah. Lokasi nonaktif/tanpa koordinat tidak digunakan.
Pegawai kantor lain tidak mendapat ketiga titik hanya karena mempunyai satu
izin kunjungan manual ke salah satunya.

Untuk otomatisasi, ubah `SIMPEG_SYNC_OFFICES_ENABLED=true`, lalu:

```bash
runuser -u www -- /www/server/php/84/bin/php artisan config:cache
runuser -u www -- /www/server/php/84/bin/php artisan schedule:list
```

Jadwal sinkronisasi berjalan setiap lima menit melalui scheduler Laravel.
Pastikan aaPanel/cron sudah menjalankan `schedule:run` setiap menit. Jika sudah
ada scheduler aplikasi ini, gunakan jadwal yang ada. Contoh untuk cron root:

```cron
* * * * * cd /www/wwwroot/ruanghadir.bkkjateng.co.id && runuser -u www -- /www/server/php/84/bin/php artisan schedule:run >> /dev/null 2>&1
```

Output otomatis tersedia di `storage/logs/simpeg-office-sync.log`; kegagalan
koneksi dicatat di log Laravel. Untuk menghentikan sinkronisasi otomatis, set
`SIMPEG_SYNC_OFFICES_ENABLED=false` dan jalankan `artisan config:cache` kembali.
Jalankan migration tambahan untuk penanda lokasi di database Ruang Hadir.
Struktur tabel SIMPEG tidak diubah.

Jika beberapa lokasi manual sempat hilang akibat sinkronisasi versi lama,
periksa audit untuk satu pegawai, lalu terapkan hanya jika pratinjau sesuai:

```bash
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:restore-manual-locations --employee=102-157
runuser -u www -- /www/server/php/84/bin/php artisan simpeg:restore-manual-locations --employee=102-157 --apply
```

Pemulihan menggunakan ID kantor yang tersimpan di audit database server.
Hanya kantor berkode aktif dengan koordinat yang dipulihkan. Jika tidak ada
audit yang cocok atau pilihan sudah berubah setelah sinkronisasi lama,
pemulihan dilewati; atur lokasi melalui menu Pegawai. Kantor utama tidak
diubah oleh pemulihan ini.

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
- Batas tanggal koreksi menggunakan hari ini di zona waktu absensi (WIB), baik
  saat membuat, mengedit, maupun menyetujui satuan/massal. Pengajuan koreksi lama
  yang masih menunggu dengan tanggal mendatang tidak dapat menghasilkan absensi.
- Persetujuan koreksi clock out tanpa clock in membuat clock in default 07:45, lalu mengisi clock out.
- Koreksi rentang tanggal hanya membuat pengajuan pada hari kerja sesuai jadwal;
  libur rutin dan tanggal libur aktif dilewati. Hari Minggu dan hari libur tetap dapat diajukan
  oleh Satpam, sedangkan pegawai lain melewatinya. Rentang tanpa hari kerja ditolak
  sebelum lampiran disimpan. Baris libur dari rentang lama yang masih menunggu
  tidak dapat disetujui menjadi absensi otomatis. Koreksi satu tanggal untuk
  pekerjaan nyata di hari libur tetap tersedia. Catatan yang sudah disetujui
  tidak dihapus atau diubah otomatis oleh aturan ini.

## Verifikasi

```bash
php artisan migrate:fresh
php artisan test
php artisan route:list
```

Jangan jalankan `migrate:fresh` pada database produksi karena menghapus tabel aplikasi.

## Rekap Breakdown

Menu **Laporan kehadiran → Rekap Breakdown** menyediakan matriks satu baris per
pegawai, sesuai susunan template Rekap Breakdown: No, NIP, Pegawai, Unit kerja,
Kantor, Jabatan, Level, Status pegawai, kode per tanggal, dan 11 total hari.
Periode awal memakai siklus tanggal 21 sampai 20 yang mencakup tanggal berjalan;
filter tanggal tetap bisa diubah, maksimal 31 hari sesuai batas laporan yang ada.
Tombol **Ekspor Rekap Breakdown** mengunduh sheet `Rekap Breakdown` dengan header
bulan bertingkat, kolom tanggal dinamis, freeze pane, dan kolom total yang sama
seperti tabel. Ekspor Excel standar tetap tersedia.

Pencarian, kantor, cabang induk, jenis kantor, status, dan cakupan admin diterapkan
sebelum agregasi dan ekspor. Pada Rekap Breakdown, filter status memilih pegawai
yang memiliki status tersebut dalam periode; tanggal lain milik pegawai terpilih
tetap dihitung sesuai cakupan akses. Riwayat harian tetap menyaring per tanggal.
Sel kosong dapat berarti hari libur, hari mendatang, atau tanggal di luar filter
kantor/cakupan akses. Hari mendatang tidak menghasilkan absent. Absensi hari ini tanpa
clock in/out belum dianggap absent/tidak lengkap sampai batas jadwal terlewati.
Satpam tetap mengikuti shift fleksibel. Hari kerja yang sudah
lewat tanpa clock in dan clock out dihitung sebagai Absent (A); hari berjalan
belum dinilai Absent untuk Satpam.

Kode umum: H hadir, A absent, NCI tanpa clock in, NCO tanpa clock out. Pengajuan disetujui dipetakan dari
SAKIT ke SDS, CUTI ke CT, DINAS_LUAR ke DLK; kode khusus yang sama dengan template
dipertahankan. Keterangan utama hanya memuat H, A, LI, NCI, NCO, DLK, SDS, dan CT.
IZN serta kode izin/cuti khusus ditambahkan ke keterangan hanya jika muncul pada
data rekap yang lolos filter. SDS diberi label Sakit dan CT diberi label Cuti
sesuai kategori yang tersedia, tanpa menyimpulkan dokumen/jenis cuti tambahan.
Cuti/izin pada hari libur tidak menggantikan hari libur. Jam dari
pengajuan izin sesuai jadwal tidak dihitung sebagai clock in/out nyata.

Unit kerja dan level dibaca secara read-only dari jabatan aktif SIMPEG yang
sudah berlaku dan master jabatan dengan lingkup kantor yang sesuai. Jika koneksi
atau metadata tidak tersedia/ambigu, Unit kerja dan Level ditampilkan `—` untuk
field yang belum dapat dipastikan; jabatan tetap memakai data Ruang Hadir jika
tidak tersedia di SIMPEG. Jenis kantor tidak digunakan sebagai pengganti Unit kerja.
Kode kantor lama 3 digit disetarakan dengan kantor induk berkode 6 digit. Nama
jabatan dan lingkup harus cocok; kode jabatan hanya membantu memilih bila ada
beberapa master bernama sama pada lingkup yang sama. Tidak ada data contoh pegawai dari
berkas template yang diimpor, dan tidak diperlukan migration database.

Total Dinas luar kota menghitung kode DLK tersendiri dan tidak digabung ke Izin.
Kode EI dan EO tidak digunakan dalam Rekap Breakdown. Libur rutin dan tanggal libur terdaftar masuk Hari libur;
kolom Hadir di luar hari kerja dan Hari tanpa jadwal tidak ditampilkan.

Absent (A) tidak menambah total No Clock In. H/NCI hanya untuk clock out tanpa
clock in, dan H/NCO untuk clock in tanpa clock out setelah batas penilaian.

### Memperbaiki koreksi rentang lama pada hari libur

Jalankan pratinjau terlebih dahulu, dengan rentang tanggal eksplisit:

```bash
php artisan attendance:repair-holiday-corrections --from=2026-11-21 --to=2026-12-18
```

Tambahkan `--employee=102-159` untuk membatasi pegawai (opsi dapat diulang), atau
`--apply` untuk menyimpan. Rentang maksimal 366 hari dan tidak boleh melewati hari
ini. Mode pratinjau tidak mengubah data. Proses hanya menangani catatan otomatis
`attendance-error-approved` pada hari tanpa jadwal kerja, dengan pengajuan rentang
yang disetujui dan alasan yang cocok. Hari kerja, koreksi satu tanggal, catatan
dengan jejak lokasi/wajah, catatan yang pernah diperbarui, dan asal yang tidak
pasti dilewati untuk diperiksa manual. Pesan pratinjau menyebutkan penyebabnya.

Untuk menyertakan koreksi hari libur yang sebelumnya dilewati, gunakan
`--include-skipped`, lalu tambahkan `--apply` setelah melihat kandidat. Mode ini
dapat membatalkan koreksi satu tanggal, koreksi yang pernah diperbarui, atau
koreksi bermetadata lokasi/wajah lama. Kehadiran Satpam pada hari Minggu dan hari libur selalu
dipertahankan, termasuk dengan opsi ini. Mode ini tetap hanya menghapus baris dengan
sumber tepat `attendance-error-approved` dan aksi clock in/out pada tanggal libur
yang mempunyai pengajuan koreksi disetujui. Catatan dengan sumber lain dan tanggal
yang masih memiliki jadwal kerja dipertahankan (Minggu pegawai selain Satpam tetap
dianggap libur). Cadangan menyimpan alasan
perluasan pemilihan dan catatan sumber lain yang dipertahankan; riwayat pengajuan
tetap ada dengan catatan pembatalan absensi koreksi.

Sebelum penghapusan, data absensi, pengajuan, dan fakta rekap terkait dicadangkan
ke disk lokal privat `storage/app/private/backups/holiday-corrections-*.json`.
Riwayat pengajuan tetap disimpan dengan catatan perbaikan; status dan pemeriksa
aslinya tidak diganti. Rekap dihitung ulang dalam transaksi yang sama. Jika
cadangan atau perhitungan gagal, perubahan database dibatalkan. Command tidak
dijalankan otomatis saat deploy atau oleh scheduler.

Pada tabel dan ekspor Rekap Breakdown, hari Minggu dan hari libur hanya menampilkan H, H/NCI, atau
H/NCO untuk Satpam. Pegawai lainnya mendapat
sel kosong dan total Hari libur, tanpa menambah Kehadiran atau NCI/NCO pada tanggal
tersebut. Aturan tampilan ini tidak menghapus catatan transaksi absensi asli.

Kolom Terlambat dan kode LI menghitung clock in melewati jadwal kerja pada hari
kerja untuk pegawai selain Satpam. Penilaian tidak membutuhkan pengajuan terlambat.

### Memperbaiki koreksi pada tanggal mendatang

Untuk memeriksa semua pegawai dalam rentang yang seluruhnya masih di masa depan:

```bash
php artisan attendance:repair-future-corrections --from=2026-12-20 --to=2026-12-31
```

Tambahkan `--apply` untuk menyimpan atau `--employee=102-159` untuk membatasi ID
pegawai (dapat diulang). Kedua tanggal wajib eksplisit, maksimal 366 hari, dan
tanggal awal harus sesudah hari ini menurut zona waktu absensi. Hari ini dan
tanggal lampau tidak dapat dipilih. Satpam mengikuti pembatasan tanggal mendatang
yang sama dengan pegawai lain.

Command hanya menghapus clock in/out bersumber `attendance-error-approved` dalam
rentang yang dipilih. Sumber lain, cuti/izin terjadwal, dan tanggal lain tetap
disimpan. Sebelum perubahan, catatan absensi, fakta rekap, dan pengajuan koreksi
disetujui yang terkait disalin ke cadangan privat
`storage/app/private/backups/future-corrections-*.json`. Pengajuan tidak dihapus;
catatan admin diberi penjelasan pembatalan absensi, dan rekap tanggal terkait
dihitung ulang dalam transaksi yang sama. Jika cadangan atau perhitungan gagal,
perubahan database dibatalkan. Tidak ada penghapusan otomatis saat deploy.

Fallback unit terkonfirmasi di `config/simpeg.php`: 111-013 memakai Divisi
Pemasaran hanya ketika jabatan aktif Staf Analis Kredit dan Appraisal di kantor
000000 tidak mempunyai master sesuai lingkup. Level terkonfirmasi untuk jabatan
tersebut adalah Staf. Fallback tidak berlaku setelah kantor/jabatan berubah, dan master SIMPEG yang sudah sesuai
selalu diutamakan. Database SIMPEG tidak diubah oleh pemetaan laporan ini.
