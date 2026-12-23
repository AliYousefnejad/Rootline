<?php

namespace Tests\Unit\Notify;

use App\Modules\Notify\Channel;
use App\Modules\Notify\ChannelFactory;
use App\Modules\Notify\Message;
use App\Modules\Notify\NotifyException;
use App\Modules\Notify\Slack;
use App\Modules\Notify\Telegram;
use App\Modules\Notify\Webhook;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Tests\TestCase;

class ChannelsTest extends TestCase
{
    private const TOKEN = '123456:AAsecretTokenValue';

    private const SECRET_PATH = '/services/T0000/B0000/hookSecretValue';

    private const BASE = 'http://service.test';

    private const TEXT = "New error in shop (production)\nOops <!channel> & co\nsrc/cart.ts:42\n"
        ."Commit 0123456789\nhttps://rootline.test/i/1";

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('zend.exception_ignore_args', '0');
        Http::preventStrayRequests();
    }

    /** @return array<string, array{string}> */
    public static function types(): array
    {
        return ['telegram' => ['telegram'], 'slack' => ['slack'], 'webhook' => ['webhook']];
    }

    /** @return array<string, array{string}> */
    public static function hookTypes(): array
    {
        return ['slack' => ['slack'], 'webhook' => ['webhook']];
    }

    private function channel(string $type, string $base = self::BASE): Channel
    {
        return ChannelFactory::make(['type' => $type, 'name' => 'ops'] + match ($type) {
            'telegram' => ['bot_token' => self::TOKEN, 'chat_id' => '-100', 'api_url' => $base],
            'slack' => ['webhook_url' => $base.self::SECRET_PATH],
            'webhook' => ['url' => $base.self::SECRET_PATH],
        });
    }

    private function message(string $title = 'Oops <!channel> & co'): Message
    {
        return new Message(
            'new', 'shop', 'production', $title, 'src/cart.ts:42', '0123456789abcdef', 'https://rootline.test/i/1',
        );
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    private function reply(int $status, array|string $body = '', array $headers = []): PromiseInterface
    {
        return Http::response($body, $status, $headers);
    }

    /** Sends, expects a failure and checks that nothing in it shows a secret. */
    private function failure(Channel $channel, ?PromiseInterface $reply = null): NotifyException
    {
        if ($reply !== null) {
            Http::swap(new Factory);
            Http::fake(['*' => $reply]);
        }
        try {
            $channel->send($this->message());
        } catch (NotifyException $error) {
            $this->assertNull($error->getPrevious());
            $this->assertHidden((string) $error);
            foreach ($error->getTrace() as $call) {
                if (str_starts_with($call['class'] ?? '', 'App\\Modules\\Notify')) {
                    $this->assertHidden(print_r($call['args'] ?? [], true));
                }
            }

            return $error;
        }
        $this->fail('expected a NotifyException');
    }

    private function assertHidden(string $shown): void
    {
        $this->assertStringNotContainsString('AAsecretTokenValue', $shown);
        $this->assertStringNotContainsString('hookSecretValue', $shown);
    }

    private function assertRetry(NotifyException $error, ?int $seconds = null): void
    {
        $this->assertTrue($error->temporary, $error->getMessage());
        $this->assertSame($seconds, $error->retryAfter);
    }

    private function assertPermanent(string $reason, NotifyException $error): void
    {
        $this->assertFalse($error->temporary);
        $this->assertSame("permanent failure: {$reason}", $error->getMessage());
    }

    public function test_telegram_sends_plain_text(): void
    {
        Http::fake(['*' => $this->reply(200, ['ok' => true, 'result' => []])]);

        // A trailing slash in `api_url` is harmless.
        $this->channel('telegram', self::BASE.'/')->send($this->message());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::BASE.'/bot'.self::TOKEN.'/sendMessage'
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('User-Agent', 'rootline')
            && json_decode($request->body(), true) === [
                'chat_id' => '-100',
                'text' => self::TEXT,
                'link_preview_options' => ['is_disabled' => true],
            ]);
    }

    public function test_requests_have_time_limits(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen): PromiseInterface {
            $seen = $options;

            return $this->reply(200);
        });
        $this->channel('webhook')->send($this->message());

        $this->assertSame([5, 10, false], [$seen['connect_timeout'], $seen['timeout'], $seen['allow_redirects']]);
    }

    public function test_telegram_cuts_long_emoji_titles(): void
    {
        Http::fake(['*' => $this->reply(200, ['ok' => true])]);
        $this->channel('telegram')->send($this->message(str_repeat('🔥', 5000)));

        $text = json_decode(Http::recorded()[0][0]->body(), true)['text'];
        $this->assertLessThanOrEqual(4096 * 2, strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')));
        $this->assertStringEndsWith('https://rootline.test/i/1', $text);
    }

    public function test_telegram_rate_limit(): void
    {
        $body = ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 7]];
        $this->assertRetry($this->failure($this->channel('telegram'), $this->reply(429, $body)), 7);

        $body['parameters']['retry_after'] = 10_000_000;
        $this->assertRetry($this->failure($this->channel('telegram'), $this->reply(429, $body)), 86400);
    }

    public function test_telegram_permanent_error_has_the_description(): void
    {
        $body = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'];

        $this->assertPermanent(
            'HTTP 400: Bad Request: chat not found',
            $this->failure($this->channel('telegram'), $this->reply(400, $body)),
        );
    }

    public function test_telegram_server_errors_and_foreign_replies_are_retried(): void
    {
        $channel = $this->channel('telegram');
        $body = ['ok' => false, 'error_code' => 500, 'description' => 'Internal'];

        $this->assertRetry($this->failure($channel, $this->reply(500, $body)));
        $this->assertRetry($this->failure($channel, $this->reply(502, '<html>Bad gateway</html>')));
        $this->assertRetry($this->failure($channel, $this->reply(200, '<html>Log in</html>')));
    }

    public function test_echoed_secrets_are_scrubbed_before_cutting(): void
    {
        // The secret crosses the 200 character limit.
        $description = str_repeat('x', 185).' '.self::TOKEN.' '.str_repeat('y', 500);
        $body = ['ok' => false, 'error_code' => 400, 'description' => $description];
        $reason = $this->failure($this->channel('telegram'), $this->reply(400, $body))->getMessage();
        $this->assertStringNotContainsString('123456', $reason);
        $this->assertSame(strlen('permanent failure: HTTP 400: ') + 200, mb_strlen($reason));
    }

    #[DataProvider('hookTypes')]
    public function test_echoed_urls_are_scrubbed(string $type): void
    {
        $echo = 'no hook at '.str_replace('/', '\/', self::SECRET_PATH);
        $error = $this->failure($this->channel($type), $this->reply(404, $echo));

        $this->assertFalse($error->temporary);
        $this->assertStringContainsString('[redacted]', $error->getMessage());
    }

    public function test_encoded_and_decoded_secrets_are_scrubbed(): void
    {
        $token = urlencode(self::TOKEN);
        $reply = $this->reply(400, ['ok' => false, 'description' => $token.' '.strtolower($token)]);
        $this->assertPermanent('HTTP 400: [redacted] [redacted]', $this->failure($this->channel('telegram'), $reply));

        $channel = ChannelFactory::make([
            'type' => 'webhook', 'name' => 'ops', 'url' => 'http://someuser:pass%21word@service.test/x?key=a%20long%2Fkey',
        ]);
        $reply = $this->reply(400, 'someuser pass!word pass%21word a long/key a+long%2Fkey service.test/x?key=a%20long%2Fkey');
        $this->assertPermanent('HTTP 400:'.str_repeat(' [redacted]', 6), $this->failure($channel, $reply));
    }

    /** Uses the real client, whose error text contains the URL. */
    #[DataProvider('types')]
    public function test_refused_connections_are_retried_without_secrets(string $type): void
    {
        Http::allowStrayRequests();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        fclose($server);

        $error = $this->failure($this->channel($type, "http://{$address}"));

        $this->assertRetry($error);
        $this->assertStringContainsString('cURL error 7', $error->getMessage());
        $this->assertStringNotContainsString('/services', $error->getMessage());
        $this->assertStringNotContainsString('123456', $error->getMessage());
    }

    #[DataProvider('types')]
    public function test_any_client_exception_is_scrubbed(string $type): void
    {
        Http::fake(fn (Request $request) => throw new RuntimeException("broken: {$request->url()}"));

        $error = $this->failure($this->channel($type));

        $this->assertRetry($error);
        $this->assertSame('temporary failure: broken: [redacted]', $error->getMessage());
    }

    public function test_a_reply_that_is_cut_short_or_too_long_keeps_its_status(): void
    {
        $status = 200;
        Http::fake(function (Request $request, array $options) use (&$status): never {
            $options['on_headers'](new Response($status, ['Retry-After' => '9']));
            while ($options['sink']->write(str_repeat('x', 16 * 1024)) > 0);
            $options['sink']->close();
            throw new RuntimeException('Unable to write to stream');
        });

        // Already delivered, so an error here would send it twice.
        $this->channel('webhook')->send($this->message());

        $status = 503;
        $error = $this->failure($this->channel('webhook'));
        $this->assertRetry($error, 9);
        $this->assertStringStartsWith('temporary failure: HTTP 503: xxx', $error->getMessage());
    }

    public function test_slack_escapes_mentions(): void
    {
        Http::fake(['*' => $this->reply(200, 'ok')]);
        $this->channel('slack')->send($this->message());

        $text = str_replace('<!channel> & co', '&lt;!channel&gt; &amp; co', self::TEXT);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.self::SECRET_PATH
            && json_decode($request->body(), true) === ['text' => $text]);
    }

    #[DataProvider('hookTypes')]
    public function test_slack_and_webhook_errors(string $type): void
    {
        $channel = $this->channel($type);

        $this->assertRetry($this->failure($channel, $this->reply(429, 'rate_limited', ['Retry-After' => '30'])), 30);
        $this->assertRetry($this->failure($channel, $this->reply(429, '', ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'])));
        $this->assertRetry($this->failure($channel, $this->reply(500)));
        $this->assertPermanent('HTTP 400: invalid_payload', $this->failure($channel, $this->reply(400, 'invalid_payload')));
        $this->assertPermanent('HTTP 404', $this->failure($channel, $this->reply(404)));
    }

    public function test_webhook_posts_the_message(): void
    {
        Http::fake(['*' => $this->reply(204)]);
        $this->channel('webhook')->send($this->message());

        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE.self::SECRET_PATH
            && $request->body() === '{"reason":"new","project":"shop","environment":"production",'
                .'"title":"Oops <!channel> & co","location":"src/cart.ts:42","commit":"0123456789abcdef",'
                .'"url":"https://rootline.test/i/1"}');
    }

    #[DataProvider('types')]
    public function test_invalid_utf8_is_sent_with_a_substitute(string $type): void
    {
        Http::fake(['*' => $this->reply(200, ['ok' => true])]);
        $this->channel($type)->send($this->message("bad \xFF byte"));

        Http::assertSent(fn (Request $request): bool => json_validate($request->body()) && str_contains($request->body(), 'bad '));
    }

    public function test_redirects_are_not_followed(): void
    {
        Http::fake([
            'service.test/*' => $this->reply(307, '', ['Location' => 'http://other.test/']),
            '*' => $this->reply(200),
        ]);

        $this->assertPermanent('HTTP 307', $this->failure($this->channel('webhook')));
        Http::assertSentCount(1);
    }

    public function test_config_is_turned_into_channels(): void
    {
        Http::fake(['*' => $this->reply(200, ['ok' => true])]);
        $telegram = ChannelFactory::make(['type' => 'telegram', 'name' => 'ops', 'bot_token' => self::TOKEN, 'chat_id' => -100_123]);
        $telegram->send($this->message());

        $this->assertInstanceOf(Telegram::class, $telegram);
        $this->assertInstanceOf(Slack::class, $this->channel('slack'));
        $this->assertInstanceOf(Webhook::class, $this->channel('webhook'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.telegram.org/bot')
            && json_decode($request->body(), true)['chat_id'] === '-100123');
    }

    #[DataProvider('types')]
    public function test_dumps_hide_secrets(string $type): void
    {
        $channel = $this->channel($type);

        $this->assertHidden(print_r($channel, true));
        $this->assertHidden(var_export($channel, true));
        $this->assertHidden((new CliDumper)->dump((new VarCloner)->cloneVar($channel), true));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): array
    {
        $telegram = ['type' => 'telegram', 'bot_token' => self::TOKEN, 'chat_id' => '1'];

        return [
            'blank token' => [['bot_token' => ' '] + $telegram, 'bot_token'],
            'malformed token' => [['bot_token' => 'sec/ret'] + $telegram, 'bot_token'],
            'empty chat id' => [['chat_id' => ''] + $telegram, 'chat_id'],
            'wrong chat id type' => [['chat_id' => ['sec/ret']] + $telegram, 'chat_id'],
            'invalid api url' => [['api_url' => 'sec/ret'] + $telegram, 'api_url'],
            'empty api url' => [['api_url' => ''] + $telegram, 'api_url'],
            'empty slack url' => [['type' => 'slack', 'webhook_url' => ''], 'webhook_url'],
            'missing slack url' => [['type' => 'slack'], 'webhook_url'],
            'empty url' => [['type' => 'webhook', 'url' => ''], 'url'],
            'relative url' => [['type' => 'webhook', 'url' => 'sec/ret'], 'url'],
            'url without host' => [['type' => 'webhook', 'url' => 'http:///sec/ret'], 'url'],
            'other scheme' => [['type' => 'webhook', 'url' => 'ftp://example.com/sec/ret'], 'url'],
            'unknown type' => [['type' => 'sec/ret'], 'type'],
            'missing type' => [[], 'type'],
        ];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidSettings')]
    public function test_invalid_settings_name_the_channel_but_not_the_value(array $config, string $setting): void
    {
        try {
            ChannelFactory::make(['name' => 'ops'] + $config);
            $this->fail('expected a NotifyException');
        } catch (NotifyException $error) {
            $this->assertFalse($error->temporary);
            $this->assertStringStartsWith("permanent failure: channel `ops`: {$setting} ", $error->getMessage());
            $this->assertStringNotContainsString('sec/ret', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
    }

    public function test_a_channel_needs_a_name(): void
    {
        $this->expectExceptionMessage('a channel has an empty name');
        ChannelFactory::make(['type' => 'slack', 'name' => ' ', 'webhook_url' => self::BASE]);
    }
}
