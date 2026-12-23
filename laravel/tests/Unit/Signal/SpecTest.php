<?php

namespace Tests\Unit\Signal;

use App\Modules\Signal\Connectors;
use App\Modules\Signal\Fingerprint;
use App\Modules\Signal\InvalidPayload;
use App\Modules\Signal\Masker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;

/** Checks this version against the cases in `/spec`, which every version of Rootline must pass. */
final class SpecTest extends TestCase
{
    #[DataProvider('maskCases')]
    public function test_masking(string $input, string $output): void
    {
        $this->assertSame($output, Masker::mask($input));
    }

    #[DataProvider('sentryCases')]
    public function test_sentry_events(object $input, mixed $output): void
    {
        $headers = new HeaderBag(['Sentry-Hook-Resource' => $input->resource]);
        $this->assertSame(self::json($output), self::json(self::parse($headers, self::json($input->body))));
    }

    public static function maskCases(): array
    {
        return self::cases('mask.json');
    }

    public static function sentryCases(): array
    {
        return self::cases('sentry.json');
    }

    private static function parse(HeaderBag $headers, string $body): array|string
    {
        try {
            $signal = Connectors::find('sentry')->parse($headers, $body);
        } catch (InvalidPayload) {
            return 'invalid';
        }
        if ($signal === null) {
            return 'ignored';
        }
        $output = [
            ...$signal->toArray(),
            'occurred_at' => $signal->occurredAt->getTimestampMs(),
            'fingerprint' => Fingerprint::of($signal),
            'suspect' => null,
        ];
        if ($frame = $signal->suspectFrame()) {
            $output['suspect'] = [
                'file' => $frame->file, 'function' => $frame->function, 'line' => $frame->line, 'in_app' => $frame->inApp,
            ];
        }

        return $output;
    }

    /** Decodes objects as objects, so that `{}` does not turn into `[]` when encoded again. */
    private static function cases(string $file): array
    {
        $text = file_get_contents(__DIR__.'/../../../../spec/'.$file);
        $cases = [];
        foreach (json_decode($text, flags: JSON_THROW_ON_ERROR) as $case) {
            if (isset($cases[$case->name])) {
                throw new \LogicException("$file has two cases named $case->name");
            }
            $cases[$case->name] = [$case->input, $case->output];
        }

        return $cases;
    }

    /** Object keys are sorted, because their order carries no meaning. */
    private static function json(mixed $value): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (is_object($value) || (is_array($value) && ! array_is_list($value))) {
                $value = array_map($sort, (array) $value);
                ksort($value, SORT_STRING);

                return (object) $value;
            }

            return is_array($value) ? array_map($sort, $value) : $value;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    }
}
