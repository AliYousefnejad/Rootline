<?php

namespace App\Jobs;

use App\Models\Fix;
use App\Models\Incident;
use App\Models\Project;
use App\Models\SignalRecord;
use App\Modules\Git\Mirrors;
use App\Modules\Signal\Frame;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Finds the suspect code of an incident in the project's repository. */
class CollectEvidence implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int CONTEXT_LINES = 6;

    private const int RECENT_COMMITS = 5;

    public int $tries = 5;

    /** A first clone may be slow. Must stay below `retry_after` in config/queue.php. */
    public int $timeout = 590;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 240];

    public function __construct(public readonly int $incidentId) {}

    public function uniqueId(): string
    {
        return (string) $this->incidentId;
    }

    public function handle(): void
    {
        $incident = Incident::findOrFail($this->incidentId);
        $row = SignalRecord::latestFor($incident->id);
        if ($row === null) {
            return;
        }

        try {
            $evidence = $this->collect($incident->project, $row);
            $incident->update(['evidence' => $evidence]);
        } catch (Throwable $e) {
            Log::warning('Could not collect evidence', ['incident' => $incident->id, 'reason' => $e->getMessage()]);
            $incident->update(['evidence' => [
                'note' => 'The repository could not be read. See the worker log.',
                'places' => [],
            ]]);
            throw $e; // the queue tries again
        }

        // A fix needs one known place in the code. With two possible commits it would be guesswork.
        if (count($evidence['places']) === 1 && $evidence['places'][0]['path'] !== null) {
            $fix = Fix::plan($incident);
            if ($fix !== null) {
                rescue(fn () => FixIncident::dispatch($fix->id));
            }
        }
    }

    /** What the code looked like where the error happened. A suspicion, not a proof. */
    private function collect(Project $project, SignalRecord $row): array
    {
        if ($row->commit_candidates === []) {
            return [
                'note' => 'The deployed commit is unknown. Report deployments, or send the commit SHA as the release.',
                'places' => [],
            ];
        }
        $mirrors = Settings::mirrors();
        $mirrors->sync($project->name, $project->repo_url, Settings::gitCredential($project));

        $frame = $row->signal()->suspectFrame();
        $note = $frame === null ? 'The error has no stack trace.' : null;
        $places = [];
        foreach ($row->commit_candidates as $sha) {
            $place = $this->lookAt($mirrors, $project, $sha, $frame);
            if ($place === null) {
                $note = 'Commit '.substr($sha, 0, 10).' is not in the repository.';

                continue;
            }
            if ($place['path'] === null && $frame !== null) {
                $note = 'The file from the stack trace was not found in the repository.';
            }
            $places[] = $place;
        }

        return ['note' => $note, 'places' => $places];
    }

    private function lookAt(Mirrors $mirrors, Project $project, string $sha, ?Frame $frame): ?array
    {
        $key = $project->name;
        if ($mirrors->resolve($key, $sha) === null) {
            return null;
        }
        $host = $project->host();
        $path = $frame ? $mirrors->findPath($key, $sha, $frame->file) : null;
        $line = $path !== null ? $frame->line : null;

        return [
            'commit' => $sha,
            'commit_url' => $host->commitUrl($project->repo_url, $sha),
            'path' => $path,
            'line' => $line,
            'line_url' => $line !== null ? $host->lineUrl($project->repo_url, $sha, $path, $line) : null,
            'code' => $line !== null ? $mirrors->lines($key, $sha, $path, $line, self::CONTEXT_LINES) : [],
            'recent_commits' => $path !== null ? $mirrors->recentCommits($key, $sha, $path, self::RECENT_COMMITS) : [],
        ];
    }
}
