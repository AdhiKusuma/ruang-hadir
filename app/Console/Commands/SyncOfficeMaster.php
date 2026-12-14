<?php

namespace App\Console\Commands;

use App\Models\Office;
use App\Services\OfficeResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncOfficeMaster extends Command
{
    protected $signature = 'offices:sync-master {--apply : Simpan pemetaan kantor setelah pratinjau}';

    protected $description = 'Cocokkan jenis dan cabang induk kantor berdasarkan kode di master cabang dan kantor';

    public function handle(): int
    {
        $master = json_decode(file_get_contents(resource_path('data/office-master-2026-12.json')), true, 512, JSON_THROW_ON_ERROR);
        $allOffices = Office::query()->get();
        $offices = $allOffices->groupBy('office_code');
        $masterNames = collect($master)->countBy(fn (array $row) => OfficeResolver::normalize($row['name']));
        $changes = [];
        $ambiguous = [];
        $masterCodes = collect($master)->pluck('code');

        foreach ($master as $row) {
            if ($row['parent_code'] && ! $masterCodes->contains($row['parent_code'])) {
                $this->error("Cabang induk {$row['parent_code']} tidak ada untuk {$row['code']}.");

                return self::FAILURE;
            }
            $candidates = $offices->get($row['code'], collect());
            $codedCount = $candidates->count();
            if ($candidates->count() > 1) {
                $candidates = $candidates->filter(fn (Office $office) =>
                    mb_strtolower(trim((string) $office->branch_name)) === mb_strtolower(trim((string) $row['parent_name']))
                );
            }
            if ($candidates->count() > 1) {
                $candidates = $candidates->filter(fn (Office $office) =>
                    mb_strtolower(trim($office->office_name)) === mb_strtolower($row['name'])
                );
            }
            if ($codedCount > 1 && $candidates->count() !== 1) {
                $ambiguous[] = $row['code'];
                continue;
            }

            $office = $candidates->first();
            if (! $office && $masterNames[OfficeResolver::normalize($row['name'])] === 1) {
                // Reuse an existing uncoded location when its name and point
                // identify the same office. Its ID may already be referenced.
                $legacy = $allOffices->filter(fn (Office $candidate) =>
                    ! $candidate->office_code
                    && OfficeResolver::normalize($candidate->office_name) === OfficeResolver::normalize($row['name'])
                    && $candidate->latitude !== null && $candidate->longitude !== null
                    && $row['latitude'] !== null && $row['longitude'] !== null
                    && OfficeResolver::distanceMeters((float) $candidate->latitude, (float) $candidate->longitude, $row['latitude'], $row['longitude']) <= 100
                );
                if ($legacy->count() > 1) {
                    $ambiguous[] = $row['code'].' (beberapa lokasi tanpa kode)';
                    continue;
                }
                $office = $legacy->first();
            }
            $attributes = [
                'office_type' => $row['type'],
                'branch_code' => $row['parent_code'],
                'branch_name' => $row['parent_name'],
            ];
            if ($office && ! $office->office_code) {
                $attributes['office_code'] = $row['code'];
            }
            if (! $office) {
                if ($row['latitude'] === null || $row['longitude'] === null) {
                    $ambiguous[] = $row['code'].' (tanpa koordinat)';
                    continue;
                }
                $attributes += [
                    'office_code' => $row['code'],
                    'office_name' => $row['name'],
                    'latitude' => $row['latitude'],
                    'longitude' => $row['longitude'],
                    'radius_m' => $row['radius_m'] ?: 100,
                    'active' => $row['active'],
                ];
                $changes[] = ['create', $office, $attributes, $row['code']];
            } elseif ($office->only(array_keys($attributes)) != $attributes) {
                $changes[] = ['update', $office, $attributes, $row['code']];
            }
        }

        $this->info(count($changes).' perubahan: '.collect($changes)->where(0, 'create')->count().' baru, '.collect($changes)->where(0, 'update')->count().' diperbarui.');
        if ($ambiguous) {
            $this->warn('Perlu diperiksa manual: '.implode(', ', $ambiguous));
        }
        if (! $this->option('apply')) {
            $this->line('Jalankan dengan --apply untuk menyimpan. Koordinat, radius, dan status kantor yang sudah ada tetap dipertahankan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes): void {
            foreach ($changes as [$action, $office, $attributes]) {
                if ($action === 'create') {
                    Office::query()->create($attributes);
                } else {
                    $office->update($attributes);
                }
            }
        });
        $this->info('Pemetaan kantor tersimpan.');

        return self::SUCCESS;
    }
}
