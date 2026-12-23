<?php

namespace App\Modules\Fix;

final readonly class RunResult
{
    /** @param ?int $code Null when it took too long and was stopped. */
    public function __construct(public ?int $code, public string $output) {}

    public function passed(): bool
    {
        return $this->code === 0;
    }

    /** Ran to the end and reported a problem. A timeout proves nothing. */
    public function failed(): bool
    {
        return $this->code !== null && $this->code !== 0;
    }
}
