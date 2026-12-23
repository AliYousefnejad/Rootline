<?php

namespace App\Modules\Notify;

/** The plain text shown in chat channels. */
final class TextComposer
{
    private const string ELLIPSIS = '…';

    private const int MAX_NAME = 100;

    private const int MAX_LOCATION = 300;

    private const int SHORT_SHA = 10;

    /**
     * Builds the message in at most $limit UTF-16 units, with the link last.
     * The title is what gets cut, so the link always survives.
     */
    public static function compose(Message $message, int $limit): string
    {
        $short = fn (string $value, int $max): string => self::truncate(self::oneLine($value), $max);

        $event = match ($message->reason) {
            'new' => 'New error',
            'regression' => 'Regression',
            'fix' => 'Fix ready for review',
            default => 'Error update',
        };
        $headline = "{$event} in ".$short($message->project, self::MAX_NAME);
        $environment = $short($message->environment, self::MAX_NAME);
        if ($environment !== '') {
            $headline .= " ({$environment})";
        }

        $sha = mb_substr(self::oneLine($message->commit ?? ''), 0, self::SHORT_SHA, 'UTF-8');
        $details = self::lines([
            $short($message->location ?? '', self::MAX_LOCATION),
            $sha === '' ? '' : "Commit {$sha}",
            self::oneLine($message->url),
        ]);

        // Two line breaks surround the title.
        $used = self::units($headline) + self::units($details) + 2;
        $title = $short($message->title, max(0, $limit - $used));

        return self::lines([$headline, $title, $details]);
    }

    /** Joins all whitespace, so untrusted text cannot add lines of its own. */
    public static function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')), ' ');
    }

    /** Cuts to $max UTF-16 units, ellipsis included, never inside a character. */
    public static function truncate(string $text, int $max): string
    {
        if (self::units($text) <= $max) {
            return $text;
        }
        if ($max < 1) {
            return '';
        }
        $room = $max - 1;
        $cut = '';
        // Every unit is at most one character, so $max characters are enough to look at.
        foreach (mb_str_split(mb_substr($text, 0, $max, 'UTF-8'), 1, 'UTF-8') as $character) {
            $room -= self::units($character);
            if ($room < 0) {
                break;
            }
            $cut .= $character;
        }

        return $cut.self::ELLIPSIS;
    }

    private static function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** @param list<string> $lines */
    private static function lines(array $lines): string
    {
        return implode("\n", array_filter($lines, fn (string $line): bool => $line !== ''));
    }
}
