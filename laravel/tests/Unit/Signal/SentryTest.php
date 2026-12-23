<?php

namespace Tests\Unit\Signal;

use App\Modules\Signal\InvalidPayload;
use App\Modules\Signal\Masker;
use App\Modules\Signal\Sentry;
use App\Modules\Signal\Signal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;

final class SentryTest extends TestCase
{
    // RFC 4231, test case 2.
    private const SECRET = 'Jefe';

    private const BODY = 'what do ya want for nothing?';

    private const SIGNATURE = '5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843';

    public function test_accepts_a_correct_signature(): void
    {
        $this->assertTrue(self::verify(self::SIGNATURE));
        $this->assertTrue(self::verify(strtoupper(self::SIGNATURE)));
    }

    public function test_rejects_any_other_signature(): void
    {
        $this->assertFalse(self::verify(self::SIGNATURE, body: self::BODY.' '));
        $this->assertFalse(self::verify(self::SIGNATURE, secret: 'other'));
        $this->assertFalse(self::verify(substr(self::SIGNATURE, 0, 32)));
        $this->assertFalse(self::verify(self::SIGNATURE.'00'));
        $this->assertFalse(self::verify(''));
        $this->assertFalse(self::verify('not hex'));
        $this->assertFalse(self::verify(hash_hmac('sha256', self::BODY, ''), secret: ''));
        $this->assertFalse((new Sentry)->verify(new HeaderBag, self::BODY, self::SECRET));
    }

    public function test_ignores_other_resources(): void
    {
        $this->assertNull(self::parse('{}', 'installation'));
        $this->assertNull((new Sentry)->parse(new HeaderBag, '{}'));
    }

    #[DataProvider('unusablePayloads')]
    public function test_rejects_unusable_payloads(string $body): void
    {
        $this->expectException(InvalidPayload::class);
        self::parse($body);
    }

    public static function unusablePayloads(): array
    {
        $bodies = [
            '', 'not json', '[]', 'null', '{"data":{}}', '{"data":[{"event_id":"1"}]}',
            '{"data":{"error":null}}', '{"data":{"error":{"event_id":""}}}', '{"data":{"error":{"event_id":5}}}',
            // Invalid UTF-8, a number out of range and too deep nesting, in a field that is not read.
            "{\"data\":{\"error\":{\"event_id\":\"1\",\"x\":\"\xFF\"}}}",
            '{"data":{"error":{"event_id":"1","x":1e999}}}',
            '{"data":{"error":{"event_id":"1","x":'.str_repeat('[', 125).str_repeat(']', 125).'}}}',
        ];

        return array_map(fn (string $body) => [$body], $bodies);
    }

    public function test_accepts_keys_that_php_objects_cannot_hold(): void
    {
        $signal = self::parse('{"data":{"error":{"event_id":"1","title":"a\"\u0000:b","x":{"\u0000App\u0000id":1}}}}');
        $this->assertSame('a":b', $signal->title);
    }

    #[DataProvider('junk')]
    public function test_tolerates_wrong_types_everywhere(mixed $junk): void
    {
        $keys = ['title', 'message', 'release', 'datetime', 'timestamp', 'web_url', 'tags', 'exception', 'environment'];
        $this->assertSame('1', self::event(array_fill_keys($keys, $junk))->externalId);

        $frame = ['filename' => $junk, 'function' => $junk, 'lineno' => $junk, 'in_app' => $junk];
        foreach ([
            $junk,
            [$junk],
            [['type' => $junk, 'value' => $junk, 'stacktrace' => $junk]],
            [['stacktrace' => ['frames' => $junk]]],
            [['stacktrace' => ['frames' => [$junk, $frame]]]],
        ] as $values) {
            $this->assertSame('1', self::event(['exception' => ['values' => $values]])->externalId);
        }
        $this->assertSame('1', self::event(['tags' => [$junk, [$junk, $junk]]])->externalId);
    }

    public static function junk(): array
    {
        return [[null], [7], [3.5], [true], ['x'], [[]], [[null, 1]], [['a' => 1]], [(object) []]];
    }

    public function test_an_object_is_not_a_list(): void
    {
        $signal = self::event(['exception' => ['values' => (object) [['type' => 'E']]]]);
        $this->assertSame('message', $signal->exceptionType);
    }

    #[DataProvider('lines')]
    public function test_reads_line_numbers(string $json, ?int $expected): void
    {
        $body = '{"data":{"error":{"event_id":"1","exception":{"values":[{"stacktrace":{"frames":[{"filename":"a","lineno":'
            .$json.'}]}}]}}}}';
        $this->assertSame($expected, self::parse($body)->frames[0]->line);
    }

    public static function lines(): array
    {
        return [
            ['42', 42], ['4294967295', 4294967295], ['4294967296', null], ['99999999999999999999', null],
            ['-1', null], ['3.5', null], ['1.0', null], ['"5"', null], ['true', null],
        ];
    }

    #[DataProvider('times')]
    public function test_reads_the_time(array $fields, string $expected): void
    {
        $this->assertSame($expected, self::event($fields)->occurredAt->format('Y-m-d H:i:s.u e'));
    }

    public static function times(): array
    {
        return [
            [['datetime' => '2026-01-15T10:30:00.1234569Z'], '2026-01-15 10:30:00.123456 UTC'],
            [['datetime' => ' 2026-01-15 10:30:00+05:30 '], '2026-01-15 05:00:00.000000 UTC'],
            [['datetime' => "2026-01-15t10:30:00\u{2212}01:00"], '2026-01-15 11:30:00.000000 UTC'],
            [['datetime' => '2024-02-29T00:00:00z'], '2024-02-29 00:00:00.000000 UTC'],
            [['timestamp' => 1768473000.123], '2026-01-15 10:30:00.123000 UTC'],
            [['datetime' => 'bad', 'timestamp' => 60], '1970-01-01 00:01:00.000000 UTC'],
        ];
    }

    #[DataProvider('unusableTimes')]
    public function test_falls_back_to_now(array $fields): void
    {
        $before = CarbonImmutable::now();
        $this->assertTrue(self::event($fields)->occurredAt->greaterThanOrEqualTo($before));
    }

    public static function unusableTimes(): array
    {
        $texts = [
            'tomorrow', '2026-01-15', '2026-01-15T10:30:00', '2026-01-15T10:30Z', '2026-02-30T00:00:00Z',
            '2026-01-15T24:00:00Z', '2026-01-15T10:30:00.Z', '2026-01-15T10:30:00+0100', '2026-01-15T10:30:00+24:00',
        ];

        return [
            [[]], [['timestamp' => 1e300]], [['timestamp' => -1e300]], [['timestamp' => '60']],
            ...array_map(fn (string $text) => [['datetime' => $text]], $texts),
        ];
    }

    public function test_falls_back_to_the_title_for_the_type(): void
    {
        $this->assertSame('PaymentError', self::event(['title' => 'PaymentError: card declined'])->exceptionType);
        $this->assertSame('message', self::event(['title' => 'Disk almost full'])->exceptionType);
        $this->assertSame('message', self::event(['title' => ': odd'])->exceptionType);
        $this->assertSame('0', self::event(['exception' => ['values' => [['value' => '0']]]])->title);
    }

    public function test_reads_the_environment(): void
    {
        $tags = [null, ['level', null], ['key' => 'environment', 'value' => 'qa']];
        $this->assertSame('qa', self::event(['tags' => $tags])->environment);
        $this->assertSame('dev', self::event(['tags' => $tags, 'environment' => 'dev'])->environment);
        $this->assertSame('production', self::event(['tags' => [['environment', null]]])->environment);
    }

    public function test_clips_long_text_on_character_boundaries(): void
    {
        $long = str_repeat("é\0", 2000);
        $signal = self::event([
            'title' => $long, 'release' => $long,
            'exception' => ['values' => [[
                'type' => $long,
                'stacktrace' => ['frames' => [['filename' => $long, 'function' => $long]]],
            ]]],
        ]);
        $this->assertSame(str_repeat('é', 500), $signal->title);
        $this->assertSame(str_repeat('é', 200), $signal->exceptionType);
        $this->assertSame(str_repeat('é', 200), $signal->release);
        $this->assertSame(str_repeat('é', 500), $signal->frames[0]->file);
        $this->assertSame(str_repeat('é', 500), $signal->frames[0]->function);
    }

    public function test_drops_blank_releases_and_unsafe_links(): void
    {
        $signal = self::event(['release' => " \u{A0}", 'web_url' => 'javascript:alert(1)']);
        $this->assertNull($signal->release);
        $this->assertNull($signal->url);
    }

    public function test_masks_everything_when_the_text_cannot_be_checked(): void
    {
        $this->assertSame('[masked]', Masker::mask("password=hunter2 \xFF"));
        $limit = ini_set('pcre.jit', '0').'|'.ini_set('pcre.backtrack_limit', '1');
        try {
            $this->assertSame('[masked]', Masker::mask('user jane@example.com not found'));
        } finally {
            [$jit, $backtrack] = explode('|', $limit);
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $backtrack);
        }
    }

    public function test_masks_long_text_without_hitting_a_limit(): void
    {
        foreach (['a.', 'eyJ-', '7', '7 ', "a\n", 'a+'] as $part) {
            $text = str_repeat($part, 200_000);
            $this->assertSame($text, Masker::mask($text));
        }
        $this->assertSame('token=[masked]', Masker::mask('token="'.str_repeat('x\"', 50_000)));
    }

    private static function verify(string $signature, string $body = self::BODY, string $secret = self::SECRET): bool
    {
        return (new Sentry)->verify(new HeaderBag(['Sentry-Hook-Signature' => $signature]), $body, $secret);
    }

    private static function parse(string $body, string $resource = 'error'): ?Signal
    {
        return (new Sentry)->parse(new HeaderBag(['Sentry-Hook-Resource' => $resource]), $body);
    }

    private static function event(array $fields): Signal
    {
        return self::parse(json_encode(['data' => ['error' => ['event_id' => '1', ...$fields]]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function test_implausible_times_become_now(): void
    {
        $before = time();
        foreach (['"timestamp":1e300', '"timestamp":1768473000500', '"timestamp":-5', '"datetime":"1900-01-01T00:00:00Z"'] as $time) {
            $body = '{"data":{"error":{"event_id":"1",'.$time.'}}}';
            $signal = (new Sentry)->parse(new HeaderBag(['Sentry-Hook-Resource' => 'error']), $body);
            $this->assertGreaterThanOrEqual($before, $signal->occurredAt->getTimestamp(), $time);
        }
    }
}
