<?php

namespace App\Modules\Ai;

final readonly class ToolCall
{
    /** @param ?array<string, mixed> $input Null when the model sent something unreadable. */
    public function __construct(public string $id, public string $name, public ?array $input) {}
}
