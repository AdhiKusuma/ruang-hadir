<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class TalentaAttendanceExport
{
    public function build(array $report, array $filters): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Ruang Hadir')->setTitle('Rekap Breakdown Kehadiran');
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $book->getActiveSheet()->setTitle('Rekap Breakdown');
        $sheet->setShowGridlines(false);
        $dateCount = $report['dates']->count();
        $lastColumn = Coordinate::stringFromColumnIndex(8 + $dateCount + count(TalentaAttendanceReport::TOTALS));
        foreach ([1 => 'Ruang Hadir BKK Jateng - Rekap Breakdown Kehadiran',
            2 => $filters['from']->toDateString().' s.d. '.$filters['to']->toDateString().' | Cutoff tanggal 20 | Data s.d. '.now(config('attendance.timezone'))->format('d/m/Y').' | Tanggal mendatang kosong',
            3 => $report['legend']] as $row => $text) {
            $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
            $sheet->setCellValueExplicit('A'.$row, $text, DataType::TYPE_STRING);
        }
        foreach (['No', 'NIP', 'Pegawai', 'Unit kerja', 'Kantor', 'Jabatan', 'Level', 'Status pegawai'] as $i => $title) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->mergeCells($col.'4:'.$col.'5');
            $sheet->setCellValue($col.'4', $title);
        }
        foreach ($report['dates']->groupBy(fn ($date) => $date->format('Y-m')) as $monthDates) {
            $first = $report['dates']->search(fn ($d) => $d->isSameDay($monthDates->first()));
            $startCol = Coordinate::stringFromColumnIndex(9 + $first);
            $endCol = Coordinate::stringFromColumnIndex(8 + $first + $monthDates->count());
            if ($startCol !== $endCol) {
                $sheet->mergeCells($startCol.'4:'.$endCol.'4');
            }
            $sheet->setCellValue($startCol.'4', $monthDates->first()->copy()->locale('id')->translatedFormat('F Y'));
        }
        foreach ($report['dates'] as $i => $date) {
            $col = Coordinate::stringFromColumnIndex(9 + $i);
            $sheet->setCellValue($col.'5', $date->day);
            $sheet->getColumnDimension($col)->setWidth(11);
        }
        $totalStart = Coordinate::stringFromColumnIndex(9 + $dateCount);
        $sheet->mergeCells($totalStart.'4:'.$lastColumn.'4')->setCellValue($totalStart.'4', 'Total (hari)');
        foreach (TalentaAttendanceReport::TOTALS as $i => $label) {
            $col = Coordinate::stringFromColumnIndex(9 + $dateCount + $i);
            $sheet->setCellValue($col.'5', $label);
            $sheet->getColumnDimension($col)->setWidth(14);
        }
        foreach ($report['employees'] as $i => $employee) {
            $row = $i + 6;
            $sheet->setCellValue('A'.$row, $i + 1);
            foreach (['employee_id', 'name', 'unit', 'office', 'job', 'level', 'employment_status'] as $j => $field) {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($j + 2).$row, (string) $employee[$field], DataType::TYPE_STRING);
            }
            foreach (array_values($employee['days']) as $j => $code) {
                $cell = Coordinate::stringFromColumnIndex(9 + $j).$row;
                $sheet->setCellValueExplicit($cell, $code, DataType::TYPE_STRING);
                $color = str_starts_with($code, 'A/') ? 'FEE2E2' : (str_starts_with($code, 'H') ? 'DCFCE7' : ($code !== '' ? 'DBEAFE' : 'F3F4F6'));
                $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
            }
            $sheet->fromArray([$employee['totals']], null, $totalStart.$row, true);
        }
        $lastRow = max(5, $report['employees']->count() + 5);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(15);
        $sheet->getStyle('A1:'.$lastColumn.'5')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getStyle('A4:'.$lastColumn.'5')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '25384A']], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER]]);
        foreach ([1 => 28, 2 => 25, 3 => 55, 4 => 26, 5 => 52] as $row => $height) {
            $sheet->getRowDimension($row)->setRowHeight($height);
        }
        foreach ([6, 16, 38, 28, 28, 32, 22, 18] as $i => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($width);
        }
        if ($lastRow > 5) {
            $sheet->getStyle('A6:'.$lastColumn.$lastRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle('I6:'.$lastColumn.$lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle($totalStart.'6:'.$lastColumn.$lastRow)->getNumberFormat()->setFormatCode('0');
            $sheet->getStyle('C6:H'.$lastRow)->getAlignment()->setWrapText(true);
            $sheet->getDefaultRowDimension()->setRowHeight(30);
        }
        $sheet->freezePane('I6')->setAutoFilter('A5:'.$lastColumn.$lastRow);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A3)->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 5);
        $sheet->getComment('A2')->getText()->createTextRun('Rekap berasal dari data Ruang Hadir dan mengikuti filter/cakupan admin. Hari mendatang tidak dihitung. Satpam mengikuti shift fleksibel tanpa LI/EI/EO atau absent otomatis. Level kosong berarti metadata SIMPEG tidak tersedia. Filter status membatasi hari yang dihitung.');

        return $book;
    }
}
