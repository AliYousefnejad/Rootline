<?php

namespace App\Models;

use App\Modules\Signal\Signal;
use Illuminate\Support\Facades\DB;

/** A stored Signal. */
class SignalRecord extends Record
{
    protected $table = 'signals';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'commit_candidates' => 'array',
            'occurred_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /** Stores a signal once. Returns its id, or null when it was delivered before. */
    public static function store(int $projectId, string $source, Signal $signal): ?int
    {
        return DB::selectOne(
            'INSERT INTO signals (project_id, source, external_id, environment, payload, occurred_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (project_id, source, external_id) DO NOTHING
             RETURNING id',
            [
                $projectId,
                $source,
                $signal->externalId,
                $signal->environment,
                json_encode($signal->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $signal->occurredAt->format('Y-m-d H:i:s.uP'),
            ],
            useReadPdo: false,
        )?->id;
    }

    public function signal(): Signal
    {
        return Signal::fromArray($this->payload);
    }

    public static function latestFor(int $incidentId): ?self
    {
        return self::where('incident_id', $incidentId)->latest('occurred_at')->latest('id')->first();
    }
}
