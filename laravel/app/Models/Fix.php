<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One try to fix an incident automatically.
 *
 * waiting -> running -> review -> merged -> worked, or no_help when the error came back.
 * Other ends: no_fix (nothing proven), closed (people rejected it), error (something broke).
 */
class Fix extends Record
{
    protected $attributes = ['status' => 'waiting', 'input_tokens' => 0, 'output_tokens' => 0];

    protected function casts(): array
    {
        return array_fill_keys(['created_at', 'started_at', 'finished_at'], 'immutable_datetime');
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Null when automatic fixes are off, this incident had its try, or today's limit is reached. */
    public static function plan(Incident $incident): ?self
    {
        if (blank(config('rootline.ai.model')) || $incident->status !== 'open') {
            return null;
        }

        return DB::transaction(function () use ($incident) {
            // The lock makes parallel jobs count one after the other.
            $project = Project::lockForUpdate()->findOrFail($incident->project_id);
            $today = self::where('project_id', $project->id)->where('created_at', '>', now()->subDay())->count();
            if (! $project->fixesAutomatically()
                || self::where('incident_id', $incident->id)->exists()
                || $today >= config('rootline.fixes.per_day')) {
                return null;
            }

            return self::create(['project_id' => $project->id, 'incident_id' => $incident->id]);
        });
    }

    public function finish(string $status, array $values = []): void
    {
        $this->update(['status' => $status, 'finished_at' => now(), ...$values]);
    }

    /** For the page. */
    public function label(): string
    {
        return match ($this->status) {
            'waiting' => 'Waiting for the worker',
            'running' => 'Looking for a fix',
            'review' => 'A proven fix is ready for your review',
            'merged' => 'Merged. Watching whether the error stays away',
            'worked' => 'The fix worked',
            'no_help' => 'The fix was deployed, but the error came back',
            'closed' => 'The fix was closed without merging',
            'no_fix' => 'No proven fix was found',
            default => 'The try stopped because of a problem',
        };
    }
}
