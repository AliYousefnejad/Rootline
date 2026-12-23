<?php

namespace App\Modules\Signal;

/** Groups occurrences of the same bug under one stable hash. */
final class Fingerprint
{
    /**
     * Everything up to and including a release directory: `/var/www/releases/20260101120000/`.
     * The directory must look like a number, version or SHA; `app/releases/notes/` is ordinary code.
     */
    private const RELEASE_DIR = '~(?:[^\s:{}]*/)?\breleases/(?:v?[0-9][\w.-]*|[0-9a-f]{7,40})/~';

    /** Line numbers in generated names: `{closure:App\Jobs\Sync::handle():42}`. */
    private const LINE_SUFFIX = '~:[0-9]+~';

    /**
     * Parts of a message that differ per occurrence: quoted values, UUIDs, hex ids, numbers.
     * `\B` before a single quote skips apostrophes, as in `can't`.
     */
    private const VARIABLE = <<<'REGEX'
        ~
        "[^"]*" | \B'[^']*' | `[^`]*`
        | \b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b
        | \b0x[0-9a-f]+\b | \b[0-9a-f]{7,}\b
        | [0-9]+
        ~xi
        REGEX;

    /**
     * Same bug, same fingerprint: hash of exception type and top application frame (file, function).
     * Without a frame, the title with its variable parts removed takes the frame's place.
     */
    public static function of(Signal $signal): string
    {
        // A type with spaces is not a class name but text taken from a title, so it may hold ids.
        $kind = preg_match(Pattern::unicode('~\s~'), $signal->exceptionType)
            ? self::replace(self::VARIABLE, '?', $signal->exceptionType)
            : $signal->exceptionType;

        $frame = $signal->suspectFrame();
        if ($frame === null) {
            return self::hash('title', $kind, self::replace(self::VARIABLE, '?', $signal->title));
        }
        $function = self::replace(self::LINE_SUFFIX, '', self::stripDeploy($frame->function ?? ''));

        return self::hash('frame', $kind, self::stripDeploy($frame->file), $function);
    }

    /** Removes the parts of a path that change with every deploy. */
    private static function stripDeploy(string $path): string
    {
        return self::replace(self::RELEASE_DIR, '', str_replace('\\', '/', $path));
    }

    private static function replace(string $pattern, string $by, string $text): string
    {
        // On a PCRE error the unchanged text still gives a stable, if less forgiving, hash.
        return preg_replace(Pattern::unicode($pattern), $by, $text) ?? $text;
    }

    /** Hashes the length before each part, so ("ab", "c") and ("a", "bc") give different results. */
    private static function hash(string ...$parts): string
    {
        return hash('sha256', implode('', array_map(fn ($part) => pack('J', strlen($part)).$part, $parts)));
    }
}
