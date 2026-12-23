<?php

namespace App\Modules\Signal;

/** One line of a stack trace. */
final readonly class Frame
{
    public function __construct(
        public string $file,
        public ?string $function,
        public ?int $line,
        public bool $inApp,
    ) {}
}
