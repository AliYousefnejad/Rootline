<?php

namespace App\Modules\Fix;

final readonly class Limits
{
    public function __construct(public int $tokens = 400_000, public int $steps = 40, public int $seconds = 1500) {}
}
