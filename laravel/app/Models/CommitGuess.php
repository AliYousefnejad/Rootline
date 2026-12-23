<?php

namespace App\Models;

/** Which commit an error came from, and how sure we are. */
final readonly class CommitGuess
{
    /** @param list<string> $candidates */
    private function __construct(public string $confidence, public array $candidates) {}

    /** The event itself named the commit. */
    public static function exact(string $sha): self
    {
        return new self('exact', [$sha]);
    }

    /** Exactly one deployment was live at that moment. */
    public static function inferred(string $sha): self
    {
        return new self('inferred', [$sha]);
    }

    /** The error fell inside a deploy window: old and new code were both running. */
    public static function ambiguous(array $shas): self
    {
        return new self('ambiguous', $shas);
    }

    public static function unknown(): self
    {
        return new self('unknown', []);
    }

    /** The commit, only when there is a single answer. */
    public function sha(): ?string
    {
        return in_array($this->confidence, ['exact', 'inferred'], true) ? $this->candidates[0] : null;
    }
}
