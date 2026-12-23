<?php

namespace App\Modules\Fix;

/** What the AI gets to know about an incident. */
final readonly class Bug
{
    public function __construct(
        public string $title,
        public string $trace,
        /** The suspect code as it was deployed, with line numbers. */
        public string $code,
        /** What an earlier fix tried without success. */
        public ?string $earlier = null,
    ) {}
}
