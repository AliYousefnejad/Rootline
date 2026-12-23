<?php

namespace App\Modules\Git;

/** Checks for every value that comes from outside before it reaches git. */
final class Validate
{
    /** Mirror key, used as a folder name. */
    public static function key(string $key): void
    {
        if (! preg_match('/\A[a-z0-9_-]{1,100}\z/', $key)) {
            throw new GitException('invalid input: key must be 1-100 of a-z, 0-9, _ and -');
        }
    }

    /** 7 to 64 hex characters: an abbreviated or full object id. */
    public static function isHex(string $value): bool
    {
        return preg_match('/\A[0-9a-fA-F]{7,64}\z/', $value) === 1;
    }

    /** A full SHA-1 or SHA-256 commit id. */
    public static function fullSha(string $sha): void
    {
        if (! self::isHex($sha) || ! in_array(strlen($sha), [40, 64], true)) {
            throw new GitException('invalid input: commit must be a full 40 or 64 hex SHA');
        }
    }

    /** A commit id, tag, branch or release name. Excludes all git revision syntax. */
    public static function rev(string $rev): void
    {
        if (! preg_match('/\A(?!-)[a-zA-Z0-9._\/@+-]{1,250}\z/', $rev) || str_contains($rev, '..')) {
            throw new GitException('invalid input: unsafe revision name');
        }
    }

    public static function path(string $path): void
    {
        if (! self::isPath($path)) {
            throw new GitException('invalid input: path must be relative and inside the repository');
        }
    }

    /** A file path relative to the repository root. */
    public static function isPath(string $path): bool
    {
        return $path !== ''
            && strlen($path) <= 4096
            && ! in_array($path[0], ['-', ':'], true)
            && ! str_contains($path, "\0")
            && mb_check_encoding($path, 'UTF-8')
            && array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }
}
