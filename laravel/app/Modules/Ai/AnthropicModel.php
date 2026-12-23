<?php

namespace App\Modules\Ai;

/** The Messages API of Anthropic. */
final readonly class AnthropicModel implements Model
{
    private const string VERSION = '2026-10-21';

    private const int MAX_TOKENS = 16_000;

    public function __construct(private Client $client, private string $model) {}

    public function reply(string $instructions, array $tools, array $history): Reply
    {
        $messages = array_map(fn ($entry) => match (true) {
            is_string($entry) => ['role' => 'user', 'content' => $entry],
            // Unchanged, because it may hold thinking blocks that only fit as they were.
            $entry instanceof Reply => ['role' => 'assistant', 'content' => $entry->raw],
            // All results of one turn belong into one message.
            default => ['role' => 'user', 'content' => array_map(
                fn ($id, string $result) => ['type' => 'tool_result', 'tool_use_id' => (string) $id, 'content' => $result],
                array_keys($entry), $entry,
            )],
        }, $history);

        $answer = $this->client->post('/messages', [
            'x-api-key' => $this->client->key, 'anthropic-version' => self::VERSION,
        ], [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            // Repeated parts of the conversation cost a fraction.
            'cache_control' => ['type' => 'ephemeral'],
            'system' => $instructions,
            'tools' => array_map(fn (Tool $tool) => [
                'name' => $tool->name, 'description' => $tool->description, 'input_schema' => $tool->schema(),
            ], $tools),
            'messages' => $messages,
        ]);

        $content = $answer['content'] ?? null;
        $stop = $answer['stop_reason'] ?? null;
        if (! is_array($content) || $stop === 'refusal') {
            throw new AiException($stop === 'refusal' ? 'the AI declined this request' : 'the AI gave an unreadable answer');
        }
        $text = '';
        $calls = [];
        foreach ($content as $i => $block) {
            if ($block['type'] === 'text') {
                $text .= $block['text'];
            } elseif ($block['type'] === 'tool_use') {
                // An empty object arrives as an empty list, and must go back as an object.
                $content[$i]['input'] = (object) $block['input'];
                // Calls of an answer that was cut off may be incomplete.
                $calls[] = new ToolCall($block['id'], $block['name'], $stop === 'tool_use' ? $block['input'] : null);
            }
        }
        $usage = $answer['usage'] ?? [];

        return new Reply(
            $text,
            $calls,
            ($usage['input_tokens'] ?? 0) + ($usage['cache_creation_input_tokens'] ?? 0) + ($usage['cache_read_input_tokens'] ?? 0),
            $usage['output_tokens'] ?? 0,
            $content,
        );
    }
}
