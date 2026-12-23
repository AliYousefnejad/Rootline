<?php

namespace App\Modules\Git;

/** Which web links to build. `Plain` has none. */
enum GitHost: string
{
    case Github = 'github';
    case Gitlab = 'gitlab';
    case Plain = 'plain';

    /** Reads `github`, `gitlab` or `plain`, ignoring case. */
    public static function parse(string $name): ?self
    {
        return self::tryFrom(strtolower(trim($name)));
    }

    /** Web page of a commit. Null for `Plain` and for input that is not a safe link. */
    public function commitUrl(string $repoUrl, string $sha): ?string
    {
        return $this->objectUrl($repoUrl, 'commit', $sha);
    }

    /** Web page of a file at a commit, scrolled to `$line`. */
    public function lineUrl(string $repoUrl, string $sha, string $path, int $line): ?string
    {
        $blob = Validate::isPath($path) ? $this->objectUrl($repoUrl, 'blob', $sha) : null;

        return $blob === null ? null : "{$blob}/".self::encode($path).'#L'.max(1, $line);
    }

    private function objectUrl(string $repoUrl, string $kind, string $sha): ?string
    {
        $separator = match ($this) {
            self::Github => '',
            self::Gitlab => '/-',
            self::Plain => null,
        };
        if ($separator === null || ! Validate::isHex($sha)) {
            return null;
        }
        $base = self::webBase($repoUrl);

        return $base === null ? null : "{$base}{$separator}/{$kind}/{$sha}";
    }

    /** Repository home page, from any URL form git accepts. */
    private static function webBase(string $repoUrl): ?string
    {
        try {
            $remote = RemoteUrl::parse(trim($repoUrl, " \t\r\n"));
        } catch (GitException) {
            return null;
        }
        // The SSH port says nothing about the web server, so it is dropped.
        $origin = $remote->scheme !== 'ssh' ? $remote->origin() : 'https://'.match ($remote->host) {
            // SSH-over-443 endpoints of the public hosts.
            'ssh.github.com' => 'github.com',
            'altssh.gitlab.com' => 'gitlab.com',
            default => $remote->host,
        };
        $path = rtrim($remote->path, '/');
        $path = rtrim(str_ends_with($path, '.git') ? substr($path, 0, -4) : $path, '/');
        if (array_intersect(explode('/', $path), ['', '.', '..']) !== []) {
            return null;
        }

        // A URL path may already be percent-encoded, so `%` is kept here.
        return "{$origin}/".str_replace('%25', '%', self::encode($path));
    }

    private static function encode(string $path): string
    {
        return str_replace('%2F', '/', rawurlencode($path));
    }
}
