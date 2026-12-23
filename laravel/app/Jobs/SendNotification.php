<?php

namespace App\Jobs;

use App\Models\Incident;
use App\Models\Notification;
use App\Models\SignalRecord;
use App\Modules\Notify\Message;
use App\Modules\Notify\NotifyException;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Sends one notification to one channel, so a broken channel cannot hold back the others. */
class SendNotification implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int MAX_ATTEMPTS = 7;

    public int $tries = self::MAX_ATTEMPTS;

    public int $timeout = 60;

    public int $uniqueFor = 3600;

    /** @var list<int> Half an hour in total. */
    public array $backoff = [30, 60, 120, 240, 480, 960];

    public function __construct(public readonly int $notificationId) {}

    public function uniqueId(): string
    {
        return (string) $this->notificationId;
    }

    public function handle(): void
    {
        $row = Notification::find($this->notificationId);
        if ($row?->status !== 'pending') {
            return;
        }
        $channel = Settings::channel($row->channel);
        if ($channel === null) {
            $row->attemptFailed('this channel is no longer configured', giveUp: true);

            return;
        }

        try {
            $channel->send($this->message($row));
        } catch (NotifyException $e) {
            $giveUp = ! $e->temporary || $row->attempts + 1 >= self::MAX_ATTEMPTS;
            Log::warning('Notification failed', [
                'notification' => $row->id, 'channel' => $row->channel, 'reason' => $e->getMessage(), 'giving_up' => $giveUp,
            ]);
            $row->attemptFailed($e->getMessage(), $giveUp);
            if (! $giveUp) {
                // The service may ask for a longer pause than ours.
                $this->release(max($e->retryAfter ?? 0, $this->backoff[$row->attempts - 1] ?? 960));
            }

            return;
        }
        $row->markSent();
    }

    private function message(Notification $row): Message
    {
        $incident = Incident::with('project', 'fix')->findOrFail($row->incident_id);
        $latest = SignalRecord::latestFor($incident->id);
        $frame = $latest?->signal()->suspectFrame();

        return new Message(
            reason: $row->reason,
            project: $incident->project->name,
            environment: $incident->environment,
            title: $incident->title,
            location: $frame ? $frame->file.($frame->line !== null ? ":{$frame->line}" : '') : null,
            commit: $latest?->commit_sha,
            url: ($row->reason === 'fix' ? $incident->fix?->request_url : null)
                ?? rtrim(config('app.url'), '/')."/incidents/{$incident->id}",
        );
    }
}
