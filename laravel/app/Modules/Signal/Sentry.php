<?php

namespace App\Modules\Signal;

use Carbon\CarbonImmutable;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Sentry webhooks: issue alerts (`event_alert`) and errors (`error`).
 *
 * Only the event ID is required. Every other field is read leniently, because SDKs differ in what
 * they send and an incomplete error report is still worth more than a rejected one.
 *
 * JSON objects are decoded to stdClass, so an array here is always a JSON list. `$a->b ?? null`
 * is null, without a warning, for any $a that is not an object.
 */
final class Sentry implements Connector
{
    private const MAX_TITLE = 500;

    private const MAX_TYPE = 200;

    private const MAX_LOCATION = 500;

    private const MAX_RELEASE = 200;

    private const MAX_ENVIRONMENT = 200;

    /** For json_decode(): accepts 127 nested levels, like the Rust version. */
    private const MAX_DEPTH = 128;

    private const RFC3339 = '/^(\d{4})-(\d\d)-(\d\d)[Tt ]((?:[01]\d|2[0-3]):[0-5]\d:(?:[0-5]\d|60))(?:\.(\d+))?([Zz]|(?:[+-]|\x{2212})(?:[01]\d|2[0-3]):[0-5]\d)\z/u';

    /** 1970 to 9999. Outside of it the value is broken, for example milliseconds sent as seconds. */
    private const MIN_TIME = 0;

    private const MAX_TIME = 253_402_300_799;

    private const MAX_ID = 200;

    private const MAX_URL = 2000;

    public function name(): string
    {
        return 'sentry';
    }

    public function verify(HeaderBag $headers, string $body, string $secret): bool
    {
        // HMAC accepts an empty key, so without this check anyone could sign for a project
        // whose secret was never set.
        if ($secret === '') {
            return false;
        }
        $signature = strtolower($headers->get('Sentry-Hook-Signature') ?? '');

        return hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    public function parse(HeaderBag $headers, string $body): ?Signal
    {
        $key = match ($headers->get('Sentry-Hook-Resource')) {
            'event_alert' => 'event',
            'error' => 'error',
            default => null,
        };
        if ($key === null) {
            return null;
        }

        return self::toSignal(self::decode($body)->data->$key ?? null);
    }

    private static function decode(string $body): mixed
    {
        try {
            try {
                $payload = json_decode($body, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                if ($e->getCode() !== JSON_ERROR_INVALID_PROPERTY_NAME) {
                    throw $e;
                }
                // PHP objects cannot hold a key that starts with NUL, as private properties cast to
                // an array have. No such key is read here, so any other name will do.
                $body = preg_replace('/"(?=\\\\u0000(?:[^"\\\\]++|\\\\.)*+"\s*+:)/', '"_', $body) ?? '';
                $payload = json_decode($body, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
            }
            // Fails on numbers such as 1e999, which PHP decodes to INF and the Rust version rejects.
            json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidPayload($e->getMessage(), previous: $e);
        }

        return $payload;
    }

    private static function toSignal(mixed $event): Signal
    {
        $externalId = self::clip(self::text($event->event_id ?? null) ?? '', self::MAX_ID);
        if ($externalId === '') {
            throw new InvalidPayload('event_id is missing');
        }

        // Chained exceptions are listed cause first; the last one is the one finally raised.
        $exceptions = array_filter(self::list($event->exception->values ?? null), is_object(...));
        $exception = array_pop($exceptions);

        // Mask before clipping: a secret cut in half may no longer be recognised.
        $title = self::clip(Masker::mask(self::rawTitle($event, $exception)), self::MAX_TITLE);
        $type = self::text($exception->type ?? null);
        $type = match (true) {
            $type !== null => Masker::mask($type),
            str_contains($title, ':') => self::trim(strstr($title, ':', true)),
            default => '',
        };

        $release = self::text($event->release ?? null) ?? self::text($event->release->version ?? null);
        $url = self::text($event->web_url ?? null);

        return new Signal(
            externalId: $externalId,
            environment: self::clip(
                self::text($event->environment ?? null) ?? self::tag($event, 'environment') ?? 'production',
                self::MAX_ENVIRONMENT,
            ),
            release: $release === null ? null : self::clip($release, self::MAX_RELEASE),
            exceptionType: self::clip($type === '' ? 'message' : $type, self::MAX_TYPE),
            title: $title,
            frames: self::frames($exception),
            occurredAt: self::occurredAt($event) ?? CarbonImmutable::now('UTC'),
            // The link is shown to people, so `javascript:` and the like must not get through.
            url: $url !== null && preg_match('~^https?://~', $url) ? self::clip($url, self::MAX_URL) : null,
        );
    }

    private static function rawTitle(stdClass $event, ?stdClass $exception): string
    {
        $parts = array_filter(
            [self::text($exception->type ?? null), self::text($exception->value ?? null)],
            is_string(...),
        );

        return self::text($event->title ?? null)
            ?? self::text($event->message ?? null)
            ?? ($parts === [] ? 'Untitled event' : implode(': ', $parts));
    }

    /**
     * Sentry lists the oldest call first, a Signal the most recent first.
     *
     * @return list<Frame>
     */
    private static function frames(?stdClass $exception): array
    {
        $frames = [];
        foreach (array_reverse(self::list($exception->stacktrace->frames ?? null)) as $frame) {
            $function = self::text($frame->function ?? null);
            $file = self::text($frame->filename ?? null)
                ?? self::text($frame->abs_path ?? null)
                ?? self::text($frame->module ?? null);
            // A frame with neither file nor function says nothing.
            if ($file === null && $function === null) {
                continue;
            }
            $line = $frame->lineno ?? null;
            $frames[] = new Frame(
                file: self::clip($file ?? '<unknown>', self::MAX_LOCATION),
                function: $function === null ? null : self::clip($function, self::MAX_LOCATION),
                line: is_int($line) && $line >= 0 && $line <= 0xFFFFFFFF ? $line : null,
                inApp: ($frame->in_app ?? null) === true,
            );
        }

        return $frames;
    }

    private static function occurredAt(stdClass $event): ?CarbonImmutable
    {
        $time = self::rfc3339(self::text($event->datetime ?? null) ?? '');
        $timestamp = $event->timestamp ?? null;
        if ($time !== null) {
            return $time->getTimestamp() >= self::MIN_TIME && $time->getTimestamp() <= self::MAX_TIME ? $time : null;
        }
        if (! (is_int($timestamp) || is_float($timestamp))) {
            return null;
        }
        $micros = round($timestamp * 1e6);
        // Checked as a float, because casting one that does not fit an int is undefined.
        if ($micros < self::MIN_TIME * 1e6 || $micros >= (self::MAX_TIME + 1) * 1e6) {
            return null;
        }
        $micros = (int) $micros;
        $fraction = ($micros % 1_000_000 + 1_000_000) % 1_000_000;

        return CarbonImmutable::createFromTimestamp(intdiv($micros - $fraction, 1_000_000), 'UTC')
            ->setMicrosecond($fraction);
    }

    /** Strict, because PHP's own parser also takes `tomorrow` and rolls February 30 over to March. */
    private static function rfc3339(string $text): ?CarbonImmutable
    {
        if (! preg_match(self::RFC3339, $text, $m)) {
            return null;
        }
        [, $year, $month, $day, $time, $fraction, $offset] = $m;
        // checkdate() rejects year 0. The calendar repeats every 400 years.
        if (! checkdate((int) $month, (int) $day, (int) $year + 400)) {
            return null;
        }
        $micros = substr(str_pad($fraction, 6, '0'), 0, 6);
        $offset = strtr($offset, ["\u{2212}" => '-', 'z' => 'Z']);

        return CarbonImmutable::parse("$year-$month-{$day}T$time.$micros$offset")->utc();
    }

    /** Finds a tag written as `["key", "value"]` or `{"key": ..., "value": ...}`. */
    private static function tag(stdClass $event, string $name): ?string
    {
        foreach (self::list($event->tags ?? null) as $tag) {
            [$key, $value] = is_array($tag)
                ? [$tag[0] ?? null, $tag[1] ?? null]
                : [$tag->key ?? null, $tag->value ?? null];
            if (self::text($key) === $name && self::text($value) !== null) {
                return self::text($value);
            }
        }

        return null;
    }

    private static function list(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** A trimmed, non-empty string. Anything else counts as missing. */
    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? self::trim($value) : '';

        return $text === '' ? null : $text;
    }

    /** Unlike trim() this knows Unicode spaces and keeps NUL. */
    private static function trim(string $text): string
    {
        return preg_replace(Pattern::unicode('~^\s++|\s++(*SKIP)\z~'), '', $text) ?? '';
    }

    /**
     * Cuts to $max characters, never inside one. Also drops NUL, which PHP puts in the names of
     * anonymous classes and PostgreSQL refuses to store.
     */
    private static function clip(string $text, int $max): string
    {
        return mb_substr(str_replace("\0", '', $text), 0, $max, 'UTF-8');
    }
}
