<?php

namespace App\Console\Commands;

use App\Models\Notification;
use Illuminate\Console\Command;

class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune
                            {--days=90 : Delete notifications older than this many days}';

    protected $description = 'Delete notifications older than the given number of days';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);

        $deleted = Notification::query()
            ->where('created_at', '<', $cutoff)
            ->delete();

        $this->info("Pruned {$deleted} notification(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
