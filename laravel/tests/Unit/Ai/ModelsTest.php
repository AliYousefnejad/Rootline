<?php

namespace Tests\Unit\Ai;

use App\Modules\Ai\AiException;
use App\Modules\Ai\ModelFactory;
use App\Modules\Ai\Tool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ModelsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function model(string $provider)
    {
        return ModelFactory::make(['provider' => $provider, 'url' => 'https://ai.example.com/v1/', 'model' => 'm', 'key' => 'the-key']);
    }

    private function tools(): array
    {
        return [new Tool('run', 'Runs.'), new Tool('read', 'Reads.', ['path' => ['type' => 'string']])];
    }

    public function test_openai_conversation(): void
    {
        $message = ['role' => 'assistant', 'content' => null, 'tool_calls' => [
            ['id' => 'a', 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{"path":"x"}']],
            ['id' => 'b', 'type' => 'function', 'function' => ['name' => 'run', 'arguments' => '{broken']],
        ]];
        Http::fake(['*' => Http::response(['choices' => [['message' => $message, 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3]])]);
        $model = $this->model('openai');
        $reply = $model->reply('rules', $this->tools(), ['hello']);
        $this->assertSame([['path' => 'x'], null, 7, 3], [$reply->calls[0]->input, $reply->calls[1]->input, $reply->inputTokens, $reply->outputTokens]);
        $model->reply('rules', $this->tools(), ['hello', $reply, ['a' => 'one', 'b' => 'two']]);

        Http::assertSent(function (Request $request) use ($message) {
            $body = json_decode($request->body());

            return $request->url() === 'https://ai.example.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer the-key')
                && is_object($body->tools[0]->function->parameters->properties)
                && count($body->messages) === 5
                && json_encode($body->messages[2]) === json_encode($message)
                && $body->messages[4]->tool_call_id === 'b' && $body->messages[4]->content === 'two';
        });
    }

    public function test_anthropic_conversation(): void
    {
        $content = '[{"type":"thinking","thinking":"","signature":"s"},{"type":"text","text":"ok"},{"type":"tool_use","id":"a","name":"run","input":{}},{"type":"tool_use","id":"b","name":"read","input":{"path":"x"}}]';
        Http::fake(['*' => Http::response('{"content":'.$content.',"stop_reason":"tool_use","usage":{"input_tokens":5,"cache_read_input_tokens":100,"output_tokens":3}}')]);
        $model = $this->model('anthropic');
        $reply = $model->reply('rules', $this->tools(), ['hello']);
        $this->assertSame(['ok', [], ['path' => 'x'], 105, 3], [$reply->text, $reply->calls[0]->input, $reply->calls[1]->input, $reply->inputTokens, $reply->outputTokens]);
        $model->reply('rules', $this->tools(), ['hello', $reply, ['a' => 'one', 'b' => 'two']]);

        Http::assertSent(function (Request $request) use ($content) {
            $body = json_decode($request->body());

            return $request->url() === 'https://ai.example.com/v1/messages'
                && $request->hasHeader('x-api-key', 'the-key') && $request->hasHeader('anthropic-version')
                && count($body->messages) === 3
                && json_encode($body->messages[1]->content) === $content
                && $body->messages[2]->role === 'user' && count($body->messages[2]->content) === 2
                && $body->messages[2]->content[1]->tool_use_id === 'b';
        });
    }

    public function test_calls_of_a_cut_off_answer_are_not_used(): void
    {
        Http::fakeSequence()
            ->push(['choices' => [['finish_reason' => 'length', 'message' => ['tool_calls' => [['id' => 'a', 'function' => ['name' => 'read', 'arguments' => '{"path":"x"}']]]]]]])
            ->push(['content' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'read', 'input' => ['path' => 'x']]], 'stop_reason' => 'max_tokens']);
        $this->assertNull($this->model('openai')->reply('', [], ['x'])->calls[0]->input);
        $this->assertNull($this->model('anthropic')->reply('', [], ['x'])->calls[0]->input);
    }

    public function test_waits_and_tries_again_when_the_service_is_busy(): void
    {
        Http::fakeSequence()->push('', 529)->push('', 429, ['Retry-After' => '30'])->push(['choices' => [['message' => ['content' => 'hi']]]]);
        $this->assertSame('hi', $this->model('openai')->reply('', [], ['x'])->text);
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(30)->seconds()]);
    }

    public function test_errors_do_not_contain_the_key(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad key the-key']], 401)]);
        try {
            $this->model('anthropic')->reply('', [], ['x']);
            $this->fail();
        } catch (AiException $e) {
            $this->assertSame('the AI answered 401: bad key [redacted]', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_a_refusal_is_an_error(): void
    {
        Http::fake(['*' => Http::response(['content' => [], 'stop_reason' => 'refusal'])]);
        $this->expectExceptionMessage('declined');
        $this->model('anthropic')->reply('', [], ['x']);
    }
}
