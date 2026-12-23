<?php

namespace App\Jobs;

use App\Models\Fix;
use App\Models\Incident;
use App\Models\Project;
use App\Models\SignalRecord;
use App\Modules\Ai\AiException;
use App\Modules\Fix\Attempt;
use App\Modules\Fix\Bug;
use App\Modules\Fix\Fixer;
use App\Modules\Fix\Limits;
use App\Modules\Fix\SandboxException;
use App\Modules\Fix\Workspace;
use App\Modules\Git\GitException;
use App\Modules\Git\GitHost;
use App\Modules\Git\MergeRequests;
use App\Modules\Git\Snapshot;
use App\Modules\Signal\Frame;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Lets the AI look for a fix and, if it is proven, opens a draft for people to review. */
class FixIncident implements ShouldQueue
{
    use Queueable;

    /** Every try costs money, so there is no second one. */
    public int $tries = 1;

    /** Must stay below `retry_after` of the `fixes` connection in config/queue.php. */
    public int $timeout = 3600;

    public function __construct(public readonly int $fixId)
    {
        $this->onConnection('fixes');
    }

    public function handle(): void
    {
        // Only one worker gets it, even if the job runs twice.
        $claimed = Fix::whereKey($this->fixId)->where('status', 'waiting')
            ->update(['status' => 'running', 'started_at' => now(), 'model' => config('rootline.ai.model')]);
        if ($claimed !== 1) {
            return;
        }
        $fix = Fix::with('incident', 'project')->findOrFail($this->fixId);

        try {
            $this->run($fix, $fix->incident, $fix->project);
        } catch (AiException|SandboxException|GitException $e) {
            // Their messages are written to be shown and hold no secrets.
            Log::warning('Fix stopped', ['fix' => $fix->id, 'reason' => $e->getMessage()]);
            $fix->finish('error', ['summary' => ucfirst($e->getMessage())]);
        } catch (Throwable $e) {
            $fix->finish('error', ['summary' => 'Something unexpected went wrong. See the worker log.']);
            throw $e;
        }
    }

    /** Called when the worker was stopped, for example by the timeout. */
    public function failed(): void
    {
        Fix::whereKey($this->fixId)->where('status', 'running')
            ->update(['status' => 'error', 'finished_at' => now(), 'summary' => 'The worker was stopped.']);
    }

    private function run(Fix $fix, Incident $incident, Project $project): void
    {
        $mirrors = Settings::mirrors();
        $mirrors->sync($project->name, $project->repo_url, Settings::gitCredential($project));
        $branch = $project->fix_branch ?? $mirrors->defaultBranch($project->name);
        $base = $mirrors->resolve($project->name, $branch) ?? throw new GitException("the branch {$branch} does not exist");
        $fix->update(['base_sha' => $base]);
        $snapshot = $mirrors->snapshot($project->name, $base);

        $workspace = new Workspace($snapshot, Settings::sandbox($project), $project->fix_setup, $project->fix_test);
        $before = $workspace->test();
        if (! $before->passed()) {
            throw new SandboxException("the tests of {$branch} do not pass without any change: ".mb_substr(trim($before->output), -500));
        }

        $limits = new Limits(tokens: config('rootline.fixes.max_tokens'));
        $attempt = (new Fixer(Settings::ai(), $snapshot, $workspace, $limits))->fix($this->bug($incident));
        $fix->update([
            'cause' => $attempt->cause, 'summary' => $attempt->summary,
            'input_tokens' => $attempt->inputTokens, 'output_tokens' => $attempt->outputTokens,
        ]);
        if (! $attempt->proven) {
            $fix->finish('no_fix');

            return;
        }
        $this->publish($fix, $incident, $project, $snapshot, $attempt, $branch);
    }

    private function publish(Fix $fix, Incident $incident, Project $project, Snapshot $snapshot, Attempt $attempt, string $target): void
    {
        $title = 'Fix: '.mb_substr(preg_replace('/\s+/u', ' ', $incident->title), 0, 100);
        $link = rtrim(config('app.url'), '/')."/incidents/{$incident->id}";
        $sha = $snapshot->commit($attempt->changes, "{$title}\n\n{$attempt->summary}\n\nIncident: {$link}\n", 'Rootline');
        // Kept even when publishing fails, so the work is not lost.
        $fix->update(['diff' => $snapshot->diff($sha)]);

        $credential = Settings::fixCredential($project);
        $branch = "rootline/fix-{$fix->id}";
        Settings::mirrors()->push($project->name, $project->repo_url, $sha, $branch, $credential);
        $fix->update(['branch' => $branch]);

        $request = null;
        if ($project->host() !== GitHost::Plain && $credential !== null) {
            $request = (new MergeRequests($project->host(), $project->repo_url, $credential))
                ->open($branch, $target, self::quiet($title), self::description($incident, $attempt, $link));
        }
        $fix->finish('review', ['request_number' => $request['number'] ?? null, 'request_url' => $request['url'] ?? null]);
        Log::info('Fix ready for review', ['fix' => $fix->id, 'incident' => $incident->id]);

        $incident->notify('fix', Settings::channelNames());
        rescue(fn () => $incident->notifications()->where('reason', 'fix')->pluck('id')
            ->each(fn (int $id) => SendNotification::dispatch($id)));
    }

    private function bug(Incident $incident): Bug
    {
        $frames = SignalRecord::latestFor($incident->id)?->signal()->frames ?? [];
        $trace = implode("\n", array_map(
            fn (Frame $f) => "{$f->file}:".($f->line ?? '?').($f->function ? " in {$f->function}" : '').($f->inApp ? '' : ' (library)'),
            array_slice($frames, 0, 40),
        ));
        $code = collect($incident->evidence['places'] ?? [])->map(fn (array $place) => $place['path']."\n".implode(
            "\n", array_map(fn (array $line) => "{$line['number']}\t{$line['text']}", $place['code']),
        ))->implode("\n\n");
        $earlier = $incident->regression_of ? Fix::firstWhere('incident_id', $incident->regression_of) : null;

        return new Bug($incident->title, $trace ?: 'None.', $code ?: 'Unknown.', $earlier?->diff);
    }

    private static function description(Incident $incident, Attempt $attempt, string $link): string
    {
        return implode("\n\n", [
            '**This change was written by an AI. Review it like any other change before you merge it.**',
            "**Error:** seen {$incident->count} times in ".self::plain($incident->environment).", see [incident {$incident->id}]({$link})",
            '**Cause:** '.self::plain($attempt->cause),
            '**Fix:** '.self::plain($attempt->summary),
            "**Checked by Rootline:**\n- The new test fails without the fix.\n- All tests pass with the fix.\n- The existing tests pass unchanged.",
        ]);
    }

    /** Text from an AI or an error must not ping people or close issues. */
    private static function quiet(string $text): string
    {
        return preg_replace('/([@#])(?=\w)/u', "$1\u{200B}", preg_replace('/\s+/u', ' ', $text));
    }

    /** The same for Markdown, where it must not load images or make links either. */
    private static function plain(string $text): string
    {
        return preg_replace('/[\\\\`*_\[\]<>!|~]/u', '\\\\$0', self::quiet($text));
    }
}
