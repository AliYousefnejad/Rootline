<?php

namespace App\Modules\Fix;

/** The result of one try. */
final readonly class Attempt
{
    /** @param array<string, string> $changes Empty unless the fix is proven. */
    public function __construct(
        public bool $proven,
        public string $cause,
        public string $summary,
        public array $changes,
        public int $inputTokens,
        public int $outputTokens,
    ) {}
}
