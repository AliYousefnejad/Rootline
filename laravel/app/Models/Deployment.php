<?php

namespace App\Models;

use Carbon\CarbonInterface;

class Deployment extends Record
{
    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    /**
     * Records what CI/CD reports. `succeeded` or `failed` closes the matching `started` row, or
     * stands alone when the pipeline only reports the end.
     */
    public static function report(int $projectId, string $environment, string $sha, string $status): self
    {
        $key = ['project_id' => $projectId, 'environment' => $environment, 'commit_sha' => $sha];
        $now = now();
        $finishedAt = $status === 'started' ? null : $now;

        if ($finishedAt !== null) {
            $open = self::where($key)->where('status', 'started')->latest('id')->first();
            if ($open !== null) {
                $open->update(['status' => $status, 'finished_at' => $finishedAt]);

                return $open;
            }
        }

        return self::create([...$key, 'status' => $status, 'started_at' => $now, 'finished_at' => $finishedAt]);
    }

    public static function guessAt(int $projectId, string $environment, CarbonInterface $at): CommitGuess
    {
        // The newest 50 before $at are far more than one deploy window needs.
        $recent = self::where(['project_id' => $projectId, 'environment' => $environment])
            ->where('started_at', '<=', $at->format('Y-m-d H:i:s.uP'))
            ->latest('started_at')
            ->limit(50)
            ->get();

        return self::guess($recent->all(), $at);
    }

    /**
     * Decides which commit was running at $at, from one environment's deployments.
     *
     * @param  list<self>  $deployments
     */
    public static function guess(array $deployments, CarbonInterface $at): CommitGuess
    {
        $live = collect($deployments)
            ->filter(fn (self $d) => $d->status === 'succeeded' && $d->finished_at <= $at)
            ->sortBy([['finished_at', 'asc'], ['id', 'asc']])
            ->last();

        $shas = $live ? [$live->commit_sha] : [];
        foreach ($deployments as $deploy) {
            $running = $deploy->started_at <= $at && ($deploy->finished_at !== null
                ? $deploy->finished_at > $at
                // Never reported as finished. A later successful deploy proves it is over.
                : $live === null || $live->finished_at < $deploy->started_at);
            if ($running && ! in_array($deploy->commit_sha, $shas, true)) {
                $shas[] = $deploy->commit_sha;
            }
        }

        return match (true) {
            $shas === [] => CommitGuess::unknown(),
            $live !== null && count($shas) === 1 => CommitGuess::inferred($shas[0]),
            default => CommitGuess::ambiguous($shas),
        };
    }

    /** SHA-1 repositories use 40 hex characters, SHA-256 repositories 64. */
    public static function isFullSha(string $value): bool
    {
        return preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/i', $value) === 1;
    }
}
