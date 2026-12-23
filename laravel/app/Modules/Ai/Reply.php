<?php

namespace App\Modules\Ai;

final readonly class Reply
{
    /**
     * @param  list<ToolCall>  $calls
     * @param  mixed  $raw  The message as the provider sent it. It goes back unchanged.
     */
    public function __construct(
        public string $text,
        public array $calls,
        public int $inputTokens,
        public int $outputTokens,
        public mixed $raw,
    ) {}
}
