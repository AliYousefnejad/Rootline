<?php

namespace App\Console\Commands;

use App\Jobs\CollectEvidence;
use App\Jobs\ProcessSignal;
use App\Jobs\SendNotification;
use App\Models\Incident;
use App\Models\Notification;
use App\Models\SignalRecord;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Rows are saved first and queued second. If Rootline stops in between, nothing is queued for
 * them. This command, run every minute by the scheduler, finds and queues such rows again.
 */
#[Signature('sweep')]
#[Description('Queue forgotten work again and delete old signals')]
class Sweep extends Command
{
    private const int BATCH = 1000;

    public function handle(): int
    {
        // Older than normal processing takes, but not so old that broken rows are retried forever.
        $window = [now()->subDay(), now()->subMinutes(2)];

        $signals = SignalRecord::whereNull('processed_at')->whereBetween('received_at', $window)->limit(self::BATCH)->pluck('id');
        $signals->each(fn (int $id) => ProcessSignal::dispatch($id));

        // A row with attempts is already being retried by the queue.
        $notifications = Notification::where(['status' => 'pending', 'attempts' => 0])
            ->whereBetween('created_at', $window)->limit(self::BATCH)->pluck('id');
        $notifications->each(fn (int $id) => SendNotification::dispatch($id));

        $incidents = Incident::whereNull('evidence')->whereBetween('last_seen', $window)->limit(self::BATCH)->pluck('id');
        $incidents->each(fn (int $id) => CollectEvidence::dispatch($id));

        $deleted = SignalRecord::where('received_at', '<', now()->subDays(config('rootline.signal_retention_days')))->delete();

        $this->line("Queued again: {$signals->count()} signals, {$notifications->count()} notifications, {$incidents->count()} incidents. Deleted: {$deleted} signals.");

        return self::SUCCESS;
    }
}
