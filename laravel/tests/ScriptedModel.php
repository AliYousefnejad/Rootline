<?php

namespace Tests;

use App\Modules\Ai\Model;
use App\Modules\Ai\Reply;
use App\Modules\Ai\ToolCall;

/** Plays a fixed list of tool calls and remembers what it was told. */
final class ScriptedModel implements Model
{
    /** @var list<string> */
    public array $heard = [];

    /** @param list<array{string, array<string, mixed>}> $script */
    public function __construct(private array $script) {}

    public function reply(string $instructions, array $tools, array $history): Reply
    {
        $last = end($history);
        $this->heard[] = is_array($last) ? implode("\n", $last) : (string) $last;
        [$name, $input] = array_shift($this->script) ?? ['give_up', ['cause' => 'end of script', 'reason' => 'none']];

        return new Reply('', [new ToolCall('c'.count($this->heard), $name, $input)], 100, 10, null);
    }
}
