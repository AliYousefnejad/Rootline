<?php

namespace App\Models;

use App\Modules\Signal\Fingerprint;
use App\Modules\Signal\Signal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class Incident extends Record
{
    protected function casts(): array
    {
        return [
            'first_seen' => 'immutable_datetime',
            'last_seen' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'evidence' => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function fix(): HasOne
    {
        return $this->hasOne(Fix::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class)->orderBy('id');
    }

    /** The newest incident for the same bug, open or resolved. */
    public static function latestForKey(int $projectId, string $environment, string $fingerprint): ?self
    {
        return self::where(['project_id' => $projectId, 'environment' => $environment, 'fingerprint' => $fingerprint])
            ->latest('id')
            ->first();
    }

    /**
     * Counts a signal on the right incident, opening one if needed. All in one transaction, so a
     * crash can neither lose nor double-count it.
     *
     * $withoutFix names a resolved incident whose fix is known to be missing from the commit this
     * signal came from: old code is still running, so it is not a regression.
     *
     * @param  list<string>  $channels
     * @return self|null The incident if this signal opened it.
     */
    public static function record(
        SignalRecord $row,
        Signal $signal,
        CommitGuess $commit,
        ?int $withoutFix,
        array $channels,
    ): ?self {
        return DB::transaction(function () use ($row, $signal, $commit, $withoutFix, $channels) {
            $row = SignalRecord::lockForUpdate()->find($row->id);
            if ($row === null || $row->processed_at !== null) {
                return null; // another worker already handled it
            }

            $fingerprint = Fingerprint::of($signal);
            $previous = self::latestForKey($row->project_id, $row->environment, $fingerprint);
            $isRepeat = $previous !== null && ($previous->status === 'open'
                || $previous->id === $withoutFix
                // The error happened before the incident was resolved, it only arrived late.
                || $row->occurred_at <= $previous->resolved_at);

            // The common case, a plain repeat, is only an UPDATE. The upsert would also be correct,
            // but PostgreSQL uses up an id on every attempt, so ids would jump by thousands.
            [$id, $opened] = $isRepeat && $previous->countRepeat($row)
                ? [$previous->id, false]
                : self::openOrCount($row, $fingerprint, $signal->title, $previous?->id);

            $row->update([
                'incident_id' => $id,
                'commit_sha' => $commit->sha(),
                'commit_confidence' => $commit->confidence,
                'commit_candidates' => $commit->candidates,
                'processed_at' => now(),
            ]);
            if (! $opened) {
                return null;
            }

            $incident = self::findOrFail($id);
            $incident->notify($incident->regression_of ? 'regression' : 'new', $channels);

            return $incident;
        });
    }

    /**
     * Saves one message per channel. The caller queues them.
     *
     * @param  list<string>  $channels
     */
    public function notify(string $reason, array $channels): void
    {
        foreach ($channels as $channel) {
            $this->notifications()->firstOrCreate(['channel' => $channel, 'reason' => $reason]);
        }
    }

    /** Returns false when the incident changed its status in the meantime. */
    private function countRepeat(SignalRecord $row): bool
    {
        $at = $row->occurred_at->format('Y-m-d H:i:s.uP');

        return DB::update(
            'UPDATE incidents SET count = count + 1, first_seen = LEAST(first_seen, ?), last_seen = GREATEST(last_seen, ?)
             WHERE id = ? AND status = ?',
            [$at, $at, $this->id, $this->status],
        ) === 1;
    }

    /**
     * The single statement that turns parallel first errors into one row with a count.
     *
     * @return array{int, bool} The incident id and whether this call created it.
     */
    private static function openOrCount(SignalRecord $row, string $fingerprint, string $title, ?int $regressionOf): array
    {
        $at = $row->occurred_at->format('Y-m-d H:i:s.uP');
        // `xmax = 0` is true only for a freshly inserted row.
        $result = DB::selectOne(
            "INSERT INTO incidents
                (project_id, environment, fingerprint, title, first_seen, last_seen, regression_of)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (project_id, environment, fingerprint) WHERE status = 'open'
             DO UPDATE SET count = incidents.count + 1,
                           first_seen = LEAST(incidents.first_seen, EXCLUDED.first_seen),
                           last_seen = GREATEST(incidents.last_seen, EXCLUDED.last_seen)
             RETURNING id, (xmax = 0) AS opened",
            [$row->project_id, $row->environment, $fingerprint, $title, $at, $at, $regressionOf],
            useReadPdo: false,
        );

        return [$result->id, $result->opened];
    }

    /** $fixCommit lets Rootline tell a failed fix from old code that is still running. */
    public function resolve(?string $fixCommit): void
    {
        $this->update(['status' => 'resolved', 'resolved_at' => now(), 'fix_commit_sha' => $fixCommit]);
    }
}
