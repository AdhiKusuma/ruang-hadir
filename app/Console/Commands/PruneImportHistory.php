<?php

namespace App\Console\Commands;

use App\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class PruneImportHistory extends Command
{
    protected $signature = 'imports:prune {--dry-run : Count expired history without deleting it}';

    protected $description = 'Clean import history: successful batches after 90 days, failed batches after 180 days';

    public function handle(): int
    {
        $successCutoff = now()->subDays(90);
        $failureCutoff = now()->subDays(180);

        $expired = ImportBatch::query()->where(function (Builder $query) use ($successCutoff, $failureCutoff): void {
            $query->where(function (Builder $success) use ($successCutoff): void {
                $success->whereNotNull('finished_at')
                    ->where('error_count', 0)
                    ->where('finished_at', '<', $successCutoff);
            })->orWhere(function (Builder $failure) use ($failureCutoff): void {
                $failure->whereNotNull('finished_at')
                    ->where('error_count', '>', 0)
                    ->where('finished_at', '<', $failureCutoff);
            })->orWhere(function (Builder $unfinished) use ($failureCutoff): void {
                // Retain active/recently updated jobs. A stalled batch is
                // eligible only after 180 days without any activity.
                $unfinished->whereNull('finished_at')
                    ->where('started_at', '<', $failureCutoff)
                    ->where('updated_at', '<', $failureCutoff);
            });
        });

        if ($this->option('dry-run')) {
            $this->info($expired->count().' riwayat import melewati masa simpan. Tidak ada data dihapus.');

            return self::SUCCESS;
        }

        $deleted = 0;
        (clone $expired)->select('id')->chunkById(500, function ($batches) use ($expired, &$deleted): void {
            // Recheck eligibility in case a job was updated while selecting.
            $deleted += (clone $expired)->whereIn('id', $batches->modelKeys())->delete();
        });

        $this->info($deleted.' riwayat import dibersihkan. Data absensi dan pengajuan tetap tersimpan.');

        return self::SUCCESS;
    }
}
