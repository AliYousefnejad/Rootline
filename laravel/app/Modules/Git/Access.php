<?php

namespace App\Modules\Git;

/** What a sync may connect to. */
final readonly class Access
{
    public function __construct(
        /** Value for GIT_ALLOW_PROTOCOL. */
        public string $protocol,
        /** Where an HTTP credential may be sent. */
        public ?string $httpOrigin = null,
    ) {}

    /** Decides whether `$url` may be cloned. */
    public static function check(string $url, bool $allowLocal): self
    {
        $local = str_starts_with($url, 'file://') ? substr($url, 7) : $url;
        if (str_starts_with($local, '/')) {
            if (! $allowLocal) {
                throw new GitException('invalid input: local repositories are not allowed');
            }
            // Not 0 is a match or invalid UTF-8.
            if (preg_match('/\p{Cc}/u', $url) !== 0) {
                throw new GitException('invalid input: unsafe repository URL');
            }

            return new self('file');
        }

        $remote = RemoteUrl::parse($url);
        if ($remote->scheme === 'http' && ! $remote->isLoopback()) {
            throw new GitException('invalid input: http is only allowed for localhost; use https');
        }

        return new self($remote->scheme, $remote->scheme === 'ssh' ? null : $remote->origin());
    }
}
