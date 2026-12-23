<?php

namespace App\Modules\Git;

/** Turns raw git output into text. */
final class Text
{
    private const int MAX_CONTEXT = 500;

    private const int MAX_LINE_CHARS = 500;

    /** Valid UTF-8, with U+FFFD for broken bytes, and at most `$chars` characters. */
    public static function utf8(string $data, ?int $chars = null): string
    {
        if (! mb_check_encoding($data, 'UTF-8')) {
            $previous = mb_substitute_character();
            mb_substitute_character(0xFFFD);
            $data = mb_scrub($data, 'UTF-8');
            mb_substitute_character($previous);
        }

        return $chars === null ? $data : mb_substr($data, 0, $chars, 'UTF-8');
    }

    /**
     * The code around `$line`. Empty if the data is binary or the line is out of range.
     *
     * @return list<array{number: int, text: string}>
     */
    public static function lines(string $data, bool $truncated, int $line, int $context): array
    {
        // The same test git uses to call a file binary.
        if ($line < 1 || $data === '' || str_contains(substr($data, 0, 8000), "\0")) {
            return [];
        }
        // Leaves out what follows the final newline: nothing, or a line cut in the middle.
        $end = $truncated || str_ends_with($data, "\n") ? strrpos($data, "\n") : strlen($data);
        // Walks through the data, because an array of all lines can need many times its memory.
        if ($end === false || $line > $count = substr_count($data, "\n", 0, $end) + 1) {
            return [];
        }
        $context = max(0, min($context, self::MAX_CONTEXT));
        $first = max(1, $line - $context);
        $last = min($count, $line + $context);
        $lines = [];
        for ($number = 1, $at = 0; $number <= $last; $number++, $at = $next + 1) {
            $next = $number === $count ? $end : strpos($data, "\n", $at);
            if ($number >= $first) {
                $text = substr($data, $at, $next - $at);
                $text = str_ends_with($text, "\r") ? substr($text, 0, -1) : $text;
                $lines[] = ['number' => $number, 'text' => self::utf8($text, self::MAX_LINE_CHARS)];
            }
        }

        return $lines;
    }
}
