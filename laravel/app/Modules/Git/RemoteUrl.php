<?php

namespace App\Modules\Git;

/** A network repository URL split into its parts. It never holds a password. */
final readonly class RemoteUrl
{
    private function __construct(
        /** https, http or ssh. */
        public string $scheme,
        public string $host,
        public ?int $port,
        /** Repository path without a leading slash. */
        public string $path,
    ) {}

    /** Accepts `https://`, `http://`, `ssh://` and `user@host:path`. */
    public static function parse(string $url): self
    {
        // Not 0 is a match or invalid UTF-8.
        if (strlen($url) > 2048 || str_starts_with($url, '-') || preg_match('/[\s\p{Z}\p{Cc}?#\\\\]/u', $url) !== 0) {
            self::fail('unsafe repository URL');
        }

        $port = null;
        if (str_contains($url, '://')) {
            [$scheme, $rest] = explode('://', $url, 2);
            if (! in_array($scheme, ['https', 'http', 'ssh'], true)) {
                self::fail('repository URL must use https or ssh');
            }
            if (! str_contains($rest, '/')) {
                self::fail('repository URL has no path');
            }
            [$authority, $path] = explode('/', $rest, 2);
            $at = strrpos($authority, '@');
            $user = $at === false ? null : substr($authority, 0, $at);
            [$host, $port] = self::splitPort($at === false ? $authority : substr($authority, $at + 1));
        } else {
            $scheme = 'ssh';
            [$address, $path] = explode(':', $url, 2) + [1 => ''];
            if (! str_contains($address, '@') || ! str_contains($url, ':')) {
                self::fail('repository URL must use https or ssh');
            }
            [$user, $host] = explode('@', $address, 2);
            if (str_starts_with($host, '[') || str_starts_with($path, ':')) {
                self::fail('unsafe repository URL');
            }
        }

        if ($user !== null && $scheme !== 'ssh') {
            self::fail('credentials are not allowed in the URL');
        }
        if ($user !== null && ! self::isName($user)) {
            self::fail('unsafe user or password in repository URL');
        }
        if (! self::isHost($host)) {
            self::fail('invalid host in repository URL');
        }
        $path = ltrim($path, '/');
        if ($path === '' || str_starts_with($path, '-')) {
            self::fail('repository URL has no valid path');
        }

        return new self($scheme, $host, $port, $path);
    }

    public function isLoopback(): bool
    {
        return in_array($this->host, ['localhost', '127.0.0.1'], true);
    }

    /** `scheme://host[:port]`, the scope of a credential. */
    public function origin(): string
    {
        return "{$this->scheme}://{$this->host}".($this->port === null ? '' : ":{$this->port}");
    }

    /** @return array{string, ?int} */
    private static function splitPort(string $address): array
    {
        // The colons inside an IPv6 literal such as `[::1]` are not a port.
        $bracket = strrpos($address, ']');
        $colon = strpos($address, ':', $bracket === false ? 0 : $bracket);
        if ($colon === false) {
            return [$address, null];
        }
        $port = substr($address, $colon + 1);
        if (! preg_match('/\A\d{1,5}\z/', $port) || (int) $port > 65535) {
            self::fail('invalid port in URL');
        }

        return [substr($address, 0, $colon), (int) $port];
    }

    private static function isName(string $name): bool
    {
        return preg_match('/\A(?!-)[a-zA-Z0-9._-]+\z/', $name) === 1;
    }

    private static function isHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return self::isName($host);
    }

    private static function fail(string $reason): never
    {
        throw new GitException("invalid input: {$reason}");
    }
}
