<?php

namespace App\Services;

use App\Models\LeaveType;
use App\Models\Office;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AttendanceExportService
{
    public function build(Collection $rows, array $filters): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Ruang Hadir')->setTitle('Laporan kehadiran pegawai');
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $names = LeaveType::pluck('name', 'code');
        $office = $filters['office_id'] ? Office::find($filters['office_id'])?->display_name : 'Semua kantor';
        $branch = ($filters['branch_office_id'] ?? '') !== ''
            ? Office::find($filters['branch_office_id'])?->display_name
            : 'Semua cabang';
        $type = $filters['office_type'] ?: 'Semua jenis';
        $statusLabels = ['' => 'Semua status', 'present' => 'Sudah masuk', 'complete' => 'Lengkap', 'late' => 'Terlambat', 'leave' => 'Izin / cuti / dinas', 'absent' => 'Belum absen', 'off' => 'Hari libur'];
        $scope = 'Cabang: '.($branch ?: 'Cabang terpilih').'; Jenis: '.$type.'; Kantor: '.($office ?: 'Kantor terpilih').'; Status: '.($statusLabels[$filters['status']] ?? 'Semua status').'; Pencarian: '.($filters['search'] ?: 'Semua pegawai');
        $summary = $book->getActiveSheet()->setTitle('Rekap pegawai');
        $detail = $book->createSheet()->setTitle('Detail harian');
        $summary->fromArray([['No.', 'ID pegawai', 'Nama pegawai', 'Kantor', 'Unit / jabatan', 'Hari kerja', 'Hadir', 'Terlambat', 'Izin / dinas', 'Belum absen', 'Hari libur', 'Terlambat (menit)']], null, 'A8');
        $detail->fromArray([['No.', 'Tanggal', 'Hari', 'ID pegawai', 'Nama pegawai', 'Kantor', 'Unit / jabatan', 'Status kehadiran', 'Masuk', 'Pulang', 'Terlambat (menit)', 'Keterangan']], null, 'A8');
        $i = 9;
        foreach ($rows as $index => $row) {
            $label = match (true) {
                $row['status'] === 'leave' => $names[$row['request_type']] ?? 'Izin / cuti / dinas',
                $row['status'] === 'off' => 'Hari libur',
                $row['status'] === 'absent' => 'Belum absen',
                $row['arrival'] === 'late' => 'Hadir terlambat',
                $row['status'] === 'present' => 'Absensi belum lengkap',
                default => 'Hadir tepat waktu',
            };
            $scheduled = $row['check_in']?->source === 'approved-leave-schedule' || $row['check_out']?->source === 'approved-leave-schedule';
            $note = $scheduled ? 'Jam sesuai jadwal; izin disetujui' : ($row['check_in'] || $row['check_out'] ? 'Absensi pegawai' : '');
            $detail->setCellValue('A'.$i, $index + 1);
            $detail->setCellValue('B'.$i, Date::PHPToExcel($row['date']->toDateString()));
            foreach (['C' => $row['date']->copy()->locale('id')->translatedFormat('l'), 'D' => $row['user']->employee_id, 'E' => $row['user']->name, 'F' => Office::displayName($row['office_name']), 'G' => $row['user']->department ?: 'Belum diisi', 'H' => $label, 'L' => $note] as $col => $value) {
                $this->text($detail, $col.$i, $value);
            }
            foreach (['I' => $row['check_in'], 'J' => $row['check_out']] as $col => $attendance) {
                if ($time = $attendance?->logged_at) {
                    $detail->setCellValue($col.$i, ($time->hour * 3600 + $time->minute * 60 + $time->second) / 86400);
                }
            }
            $detail->setCellValue('K'.$i, $row['status'] === 'leave' ? 0 : $row['late_minutes']);
            $i++;
        }
        $i = 9;
        foreach ($rows->groupBy(fn ($row) => (string) $row['user']->employee_id)->sortBy(fn ($group) => $group->first()['user']->name) as $group) {
            $row = $group->first();
            $summary->setCellValue('A'.$i, $i - 8);
            foreach (['B' => $row['user']->employee_id, 'C' => $row['user']->name, 'D' => Office::displayName($row['office_name']), 'E' => $row['user']->department ?: 'Belum diisi'] as $col => $value) {
                $this->text($summary, $col.$i, $value);
            }
            $summary->fromArray([[
                $group->where('status', '!=', 'off')->count(),
                $group->whereIn('status', ['present', 'complete'])->count(),
                $group->filter(fn ($r) => $r['status'] !== 'leave' && $r['arrival'] === 'late')->count(),
                $group->where('status', 'leave')->count(),
                $group->where('status', 'absent')->count(),
                $group->where('status', 'off')->count(),
                $group->where('status', '!=', 'leave')->sum('late_minutes'),
            ]], null, 'F'.$i, true);
            $i++;
        }
        $this->style($summary, $i - 1, 'RekapPegawai', 'Rekap kehadiran pegawai', $filters, $scope,
            'Hadir termasuk terlambat. Hari libur tidak disertakan pada ekspor Semua status.', [6, 18, 42, 30, 34, 14, 12, 14, 16, 16, 14, 22]);
        $this->style($detail, $rows->count() + 8, 'DetailKehadiran', 'Detail kehadiran harian', $filters, $scope,
            'Jam izin mengikuti jadwal. Hari libur hanya muncul jika dipilih melalui filter status.', [6, 15, 14, 18, 42, 30, 34, 26, 12, 12, 22, 44]);
        $summary->freezePane('C9');
        $detail->freezePane('E9');
        if ($i > 9) $summary->getStyle('F9:L'.($i - 1))->getNumberFormat()->setFormatCode('#,##0');
        if ($rows->isNotEmpty()) {
            $last = $rows->count() + 8;
            $detail->getStyle('B9:B'.$last)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $detail->getStyle('I9:J'.$last)->getNumberFormat()->setFormatCode('hh:mm');
            $detail->getStyle('K9:K'.$last)->getNumberFormat()->setFormatCode('#,##0');
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function text(Worksheet $sheet, string $cell, mixed $value): void
    {
        // Names and identifiers remain literal text, including leading zeros.
        $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
    }

    private function style(Worksheet $sheet, int $last, string $tableName, string $title, array $filters, string $scope, string $note, array $widths): void
    {
        $sheet->setShowGridlines(false);
        $this->text($sheet, 'A2', $title.' · Ruang Hadir');
        $this->text($sheet, 'A3', 'Periode: '.$filters['from']->format('d/m/Y').' – '.$filters['to']->format('d/m/Y'));
        $this->text($sheet, 'A4', $scope);
        $this->text($sheet, 'A5', 'Diekspor: '.now(config('attendance.timezone'))->format('d/m/Y H:i').' '.config('attendance.timezone'));
        $this->text($sheet, 'A6', ($tableName === 'RekapPegawai' ? 'Jumlah pegawai: ' : 'Jumlah baris: ').max(0, $last - 8));
        $this->text($sheet, 'A7', $note);
        $sheet->getStyle('A2')->getFont()->setSize(15)->setBold(true);
        $sheet->getStyle('A3:A7')->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('64748B'));
        $sheet->getStyle('A8:L8')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '25384A']], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true]]);
        $sheet->getRowDimension(2)->setRowHeight(26);
        $sheet->getRowDimension(8)->setRowHeight(32);
        foreach ($widths as $index => $width) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        if ($last >= 9) {
            $sheet->getStyle('A9:L'.$last)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
            for ($row = 9; $row <= $last; $row++) $sheet->getRowDimension($row)->setRowHeight(32);
            $table = new Table('A8:L'.$last, $tableName);
            $table->getStyle()->setTheme(TableStyle::TABLE_STYLE_MEDIUM2)->setShowRowStripes(true);
            $sheet->addTable($table);
        } else {
            $this->text($sheet, 'A9', 'Tidak ada data sesuai filter.');
            $sheet->setAutoFilter('A8:L8');
        }
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A3)->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(8, 8);
        $sheet->getHeaderFooter()->setOddFooter('&L Ruang Hadir &R Halaman &P dari &N');
    }
}
