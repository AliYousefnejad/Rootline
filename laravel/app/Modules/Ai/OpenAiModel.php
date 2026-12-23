<?php

namespace App\Modules\Ai;

/** The chat completions API of OpenAI. Most other providers and local servers offer it too. */
final readonly class OpenAiModel implements Model
{
    public function __construct(private Client $client, private string $model) {}

    public function reply(string $instructions, array $tools, array $history): Reply
    {
        $messages = [['role' => 'system', 'content' => $instructions]];
        foreach ($history as $entry) {
            array_push($messages, ...match (true) {
                is_string($entry) => [['role' => 'user', 'content' => $entry]],
                $entry instanceof Reply => [$entry->raw],
                default => array_map(
                    fn ($id, string $result) => ['role' => 'tool', 'tool_call_id' => (string) $id, 'content' => $result],
                    array_keys($entry), $entry,
                ),
            });
        }
        $answer = $this->client->post('/chat/completions', [
            'Authorization' => $this->client->key === '' ? null : "Bearer {$this->client->key}",
        ], [
            'model' => $this->model,
            'messages' => $messages,
            'tools' => array_map(fn (Tool $tool) => ['type' => 'function', 'function' => [
                'name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->schema(),
            ]], $tools),
        ]);

        $message = $answer['choices'][0]['message'] ?? null;
        if (! is_array($message)) {
            throw new AiException('the AI gave an unreadable answer');
        }
        // Calls of an answer that was cut off may be incomplete.
        $cut = ($answer['choices'][0]['finish_reason'] ?? null) === 'length';
        $calls = array_map(fn (array $call) => new ToolCall(
            (string) $call['id'],
            (string) $call['function']['name'],
            $cut ? null : self::input($call['function']['arguments'] ?? ''),
        ), $message['tool_calls'] ?? []);

        return new Reply(
            (string) ($message['content'] ?? ''),
            $calls,
            (int) ($answer['usage']['prompt_tokens'] ?? 0),
            (int) ($answer['usage']['completion_tokens'] ?? 0),
            $message,
        );
    }

    private static function input(string $json): ?array
    {
        $input = json_decode($json === '' ? '{}' : $json, true);

        return is_array($input) ? $input : null;
    }
}
