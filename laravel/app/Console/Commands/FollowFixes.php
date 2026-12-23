<?php

namespace App\Console\Commands;

use App\Jobs\FixIncident;
use App\Models\Deployment;
use App\Models\Fix;
use App\Models\SignalRecord;
use App\Modules\Git\GitException;
use App\Modules\Git\GitHost;
use App\Modules\Git\MergeRequests;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Watches what happens to a fix after it was handed over. The scheduler runs it every five minutes. */
#[Signature('fixes:follow')]
#[Description('Follow merge requests and resolve incidents whose fix worked')]
class FollowFixes extends Command
{
    public function handle(): int
    {
        // Jobs that were lost or killed.
        Fix::where('status', 'waiting')->whereBetween('created_at', [now()->subDay(), now()->subMinutes(10)])
            ->pluck('id')->each(fn (int $id) => FixIncident::dispatch($id));
        Fix::where('status', 'running')->where('started_at', '<', now()->subHours(2))
            ->update(['status' => 'error', 'finished_at' => now(), 'summary' => 'The worker was stopped.']);

        Fix::with('incident', 'project')->whereIn('status', ['review', 'merged'])->each(function (Fix $fix) {
            try {
                if ($fix->status === 'review') {
                    $this->checkReview($fix);
                }
                if ($fix->status === 'merged') {
                    $this->checkResult($fix);
                }
            } catch (GitException $e) {
                Log::warning('Could not follow a fix', ['fix' => $fix->id, 'reason' => $e->getMessage()]);
            }
        });

        return self::SUCCESS;
    }

    private function checkReview(Fix $fix): void
    {
        $project = $fix->project;
        $credential = Settings::fixCredential($project);
        if ($fix->request_number === null || $credential === null || $project->host() === GitHost::Plain) {
            return;
        }
        $status = (new MergeRequests($project->host(), $project->repo_url, $credential))->status($fix->request_number);
        if ($status['state'] === 'merged' && $status['sha'] !== null) {
            $fix->update(['status' => 'merged', 'merge_sha' => $status['sha']]);
        } elseif ($status['state'] === 'closed') {
            $fix->update(['status' => 'closed']);
        }
    }

    /** Resolves the incident once the fix is deployed and the error stayed away. */
    private function checkResult(Fix $fix): void
    {
        [$project, $incident] = [$fix->project, $fix->incident];
        if ($incident->status !== 'open') {
            $fix->update(['status' => 'worked']); // somebody was faster

            return;
        }
        $mirrors = Settings::mirrors();
        if ($mirrors->resolve($project->name, $fix->merge_sha) === null) {
            $mirrors->sync($project->name, $project->repo_url, Settings::gitCredential($project));
        }
        $hasFix = fn (string $sha) => $mirrors->contains($project->name, $sha, $fix->merge_sha) === true;

        // The version that runs now must contain the fix, also after a rollback.
        $deploys = Deployment::where(['project_id' => $project->id, 'environment' => $incident->environment, 'status' => 'succeeded'])
            ->where('finished_at', '>=', $fix->created_at)->oldest('finished_at')->get();
        if ($deploys->isEmpty() || ! $hasFix($deploys->last()->commit_sha)) {
            return;
        }
        $since = $deploys->reverse()->takeWhile(fn (Deployment $d) => $hasFix($d->commit_sha))->last()->finished_at;

        $cameBack = SignalRecord::where('incident_id', $incident->id)->whereNotNull('commit_sha')
            ->where('occurred_at', '>', $since->format('Y-m-d H:i:s.uP'))->distinct()->pluck('commit_sha')->contains($hasFix);
        if ($cameBack) {
            $fix->update(['status' => 'no_help']);

            return;
        }
        if ($since->lte(now()->subHours(config('rootline.fixes.quiet_hours')))) {
            $incident->resolve($mirrors->resolve($project->name, $fix->merge_sha));
            $fix->update(['status' => 'worked']);
            Log::info('Incident resolved by its fix', ['incident' => $incident->id, 'fix' => $fix->id]);
        }
    }
}
