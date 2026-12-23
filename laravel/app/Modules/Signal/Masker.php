<?php

namespace App\Modules\Signal;

/**
 * Masks secrets and personal data in free text such as error titles.
 *
 * When in doubt this masks too much rather than too little: a less readable title is a smaller
 * problem than a stored password.
 *
 * `(*SKIP)` and possessive quantifiers (`*+`) do not change what matches. They keep long hostile
 * input from taking quadratic time or exhausting PCRE's stack.
 */
final class Masker
{
    private const MASKED = '[masked]';

    /** `scheme://user:pass@host`, also `scheme://token@host`. */
    private const URL_CREDENTIALS = '~\b([a-z][a-z0-9+.-]*+(*SKIP)://)[^\s/?#]+@~i';

    /**
     * `password=x`, `DB_PASSWORD: "x y"`, `'token' => 'x'`, `Authorization: Bearer x`, JSON.
     * The separator must follow the key directly, so `TokenMismatchException: ...` is left alone,
     * and the value cannot start with `:` or `=`, so `Token::parse` and `token == x` are too.
     */
    private const KEY_VALUE = <<<'REGEX'
        ~
        (
            (?: password | passwd | pwd | secret | token | authorization
              | (?:api|access|private)[_-]?key )
            \\?["']? \s*+ (?: => | [:=] ) \s*+
        )
        (?: (?:bearer|basic|digest|token) \s++ )?
        (?:
            \[masked\]                             # already masked, keep what follows
          | \\" [^"]*+ (?:"|\z)                    # quoted inside an escaped JSON string
          | "  (?: [^"\\]++ | \\. )*+ (?:"|\\?\z)  # a cut-off title may lack the closing quote
          | '  (?: [^'\\]++ | \\. )*+ (?:'|\\?\z)
          | [^\s&:=>] [^\s&]*+
        )
        ~xis
        REGEX;

    private const AUTH_SCHEME = '~\b(bearer|basic)\s++([a-z0-9._\~+/=-]{8,})~i';

    private const JWT = '~\beyJ[\w-]{5,}+(*SKIP)\.[\w-]{5,}+(?:\.[\w-]*+)?~';

    /** The last part must be letters, so `lodash@4.17.21` is not an email. `%40` is a URL-encoded `@`. */
    private const EMAIL = '~[\w.+\'-]++(*SKIP)(?:@|%40)(?:[\w-]++\.)+\p{L}{2,}\b~';

    /** At least 13 digits, optionally grouped by single spaces or dashes. */
    private const DIGIT_RUN = '~[0-9](?:[ -]?[0-9]){12}(?:[ -]?[0-9]++)*+~';

    private const IPV4 = '~\b(?:(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\b~';

    /** Replaces secrets and personal data in $text by `[masked]`. */
    public static function mask(string $text): string
    {
        $all = fn (): string => self::MASKED;
        $steps = [
            [self::URL_CREDENTIALS, fn (array $m) => $m[1].self::MASKED.'@'],
            [self::KEY_VALUE, fn (array $m) => $m[1].self::MASKED],
            [self::AUTH_SCHEME, fn (array $m) => self::looksLikeToken($m[2]) ? "$m[1] ".self::MASKED : $m[0]],
            [self::JWT, $all],
            [self::EMAIL, $all],
            [self::DIGIT_RUN, fn (array $m) => self::containsCard($m[0]) ? self::MASKED : $m[0]],
            [self::IPV4, $all],
        ];
        foreach ($steps as [$pattern, $replace]) {
            $text = preg_replace_callback(Pattern::unicode($pattern), $replace, $text);
            if ($text === null) {
                // Invalid UTF-8 or a PCRE limit: the text was not checked, so none of it may pass.
                return self::MASKED;
            }
        }

        return $text;
    }

    /** Tells `Basic dXNlcjpwYXNz` from ordinary words, as in `Basic authentication failed`. */
    private static function looksLikeToken(string $word): bool
    {
        return strlen($word) >= 20 || preg_match('/[0-9=]|.[A-Z]/', $word) === 1;
    }

    /**
     * Tries every sequence of whole groups, because a number may stand right before the card:
     * `order 12 4111 1111 1111 1111`.
     */
    private static function containsCard(string $run): bool
    {
        $groups = explode(' ', strtr($run, '-', ' '));
        foreach ($groups as $start => $_) {
            $digits = '';
            for ($i = $start; isset($groups[$i]); $i++) {
                $digits .= $groups[$i];
                if (strlen($digits) > 19) {
                    break;
                }
                if (strlen($digits) >= 13 && self::passesLuhn($digits)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The checksum used by payment cards. Filters out most other long numbers. */
    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        foreach (str_split(strrev($digits)) as $i => $digit) {
            $value = (int) $digit * ($i % 2 + 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }
}
