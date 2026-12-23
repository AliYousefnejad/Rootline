<?php

namespace App\Modules\Signal;

/**
 * Gives `\w`, `\s`, `\b` and `\B` the exact Unicode meaning they have in the Rust version. PCRE's
 * own (*UCP) classes differ: they count `²` as a letter and U+180E as a space, for example.
 */
final class Pattern
{
    private const WORD = '\p{Alphabetic}\p{M}\p{Nd}\p{Pc}\x{200C}\x{200D}';

    private const BOUNDARY = '(?:(?<!['.self::WORD.'])(?=['.self::WORD.'])|(?<=['.self::WORD.'])(?!['.self::WORD.']))';

    /** `\w` may only be used inside `[...]`. */
    public static function unicode(string $pattern): string
    {
        return strtr($pattern, [
            '\w' => self::WORD,
            '\s' => '\p{White_Space}',
            '\b' => self::BOUNDARY,
            '\B' => '(?!'.self::BOUNDARY.')',
        ]).'u';
    }
}
