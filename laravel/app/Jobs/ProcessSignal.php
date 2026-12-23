<?php

namespace App\Jobs;

use App\Models\CommitGuess;
use App\Models\Deployment;
use App\Models\Incident;
use App\Models\Project;
use App\Models\SignalRecord;
use App\Modules\Git\GitException;
use App\Modules\Signal\Fingerprint;
use App\Modules\Signal\Signal;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Signal in, incident out. */
class ProcessSignal implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [5, 10, 20, 40, 80];

    public function __construct(public readonly int $signalId) {}

    public function uniqueId(): string
    {
        return (string) $this->signalId;
    }

    public function handle(): void
    {
        $row = SignalRecord::find($this->signalId);
        if ($row === null || $row->processed_at !== null) {
            return;
        }
        $project = Project::findOrFail($row->project_id);
        $signal = $row->signal();

        // Git may be slow, so it runs before the transaction, not inside it.
        $commit = $this->findCommit($project, $row, $signal);
        $withoutFix = $this->resolvedWithoutFix($project, $row, $signal, $commit);

        $incident = Incident::record($row, $signal, $commit, $withoutFix, Settings::channelNames());
        if ($incident === null) {
            return;
        }
        Log::info('Incident opened', ['incident' => $incident->id, 'project' => $project->name]);

        // The rows are saved, so if queueing fails here the sweep command picks them up.
        rescue(function () use ($incident) {
            $incident->notifications->each(fn ($n) => SendNotification::dispatch($n->id));
            CollectEvidence::dispatch($incident->id);
        });
    }

    /** The release named by the event wins. Otherwise the deployment history decides. */
    private function findCommit(Project $project, SignalRecord $row, Signal $signal): CommitGuess
    {
        if ($signal->release !== null) {
            if (Deployment::isFullSha($signal->release)) {
                return CommitGuess::exact(strtolower($signal->release));
            }
            // A short SHA or a tag. Only git can translate it. Unknown names are not an error:
            // many tools send version numbers that are not in git at all.
            try {
                $sha = Settings::mirrors()->resolve($project->name, $signal->release);
                if ($sha !== null) {
                    return CommitGuess::exact($sha);
                }
            } catch (GitException $e) {
                Log::debug('Release is not a known commit', ['reason' => $e->getMessage()]);
            }
        }

        return Deployment::guessAt($row->project_id, $row->environment, $row->occurred_at);
    }

    /** The id of the resolved incident whose fix is provably missing from this commit. */
    private function resolvedWithoutFix(Project $project, SignalRecord $row, Signal $signal, CommitGuess $commit): ?int
    {
        if ($commit->sha() === null) {
            return null;
        }
        $previous = Incident::latestForKey($row->project_id, $row->environment, Fingerprint::of($signal));
        if ($previous?->status !== 'resolved' || $previous->fix_commit_sha === null) {
            return null;
        }
        try {
            $contains = Settings::mirrors()->contains($project->name, $commit->sha(), $previous->fix_commit_sha);
        } catch (GitException $e) {
            // When unsure, report a regression: a false alarm is better than silence.
            Log::warning('Could not compare commits', ['reason' => $e->getMessage()]);

            return null;
        }

        return $contains === false ? $previous->id : null;
    }
}
