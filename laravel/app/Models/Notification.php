<?php

namespace App\Models;

/** One message to one channel. */
class Notification extends Record
{
    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime'];
    }

    public function markSent(): void
    {
        $this->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
    }

    /** $giveUp stops further tries. */
    public function attemptFailed(string $error, bool $giveUp): void
    {
        $this->update([
            'attempts' => $this->attempts + 1,
            'last_error' => $error,
            'status' => $giveUp ? 'failed' : $this->status,
        ]);
    }
}
