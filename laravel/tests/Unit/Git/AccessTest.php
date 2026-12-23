<?php

namespace Tests\Unit\Git;

use App\Modules\Git\Access;
use App\Modules\Git\GitException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AccessTest extends TestCase
{
    #[TestWith(['https://github.com/o/r.git', 'https', 'https://github.com'])]
    #[TestWith(['https://git.example.com:8443/g/s/r', 'https', 'https://git.example.com:8443'])]
    #[TestWith(['http://localhost:3000/o/r', 'http', 'http://localhost:3000'])]
    #[TestWith(['http://127.0.0.1/o/r', 'http', 'http://127.0.0.1'])]
    #[TestWith(['ssh://git@git.example.com:2222/g/r.git', 'ssh', null])]
    #[TestWith(['ssh://[::1]:22/r', 'ssh', null])]
    #[TestWith(['git@github.com:o/r.git', 'ssh', null])]
    public function test_accepts_network_urls(string $url, string $protocol, ?string $origin): void
    {
        $access = Access::check($url, false);
        $this->assertSame([$protocol, $origin], [$access->protocol, $access->httpOrigin]);
    }

    public static function unsafeUrls(): array
    {
        return array_map(fn (string $url) => [$url], [
            '',
            '-u/x',
            '--upload-pack=touch /tmp/x',
            'ext::sh -c id',
            'ext::id',
            'git@ext::id',
            'fd::17',
            'git://github.com/o/r',
            'ftp://host/r',
            'http://github.com/o/r',
            'http://localhost.evil.com/o/r',
            'http://localhost@evil.com/o/r',
            'https://user:pass@github.com/o/r',
            'https://token@github.com/o/r',
            'https://github.com/o/r?private_token=x',
            'https://github.com',
            'https://github.com//',
            'https:///o/r',
            'https://host:notaport/r',
            'https://host:65536/r',
            'https://host:/r',
            'https://[::x]/r',
            'ssh://git:pass@host/r',
            'ssh://-oProxyCommand=id/r',
            'ssh://git@-oProxyCommand=id/r',
            'git@-oProxyCommand=id:r',
            '-git@host:r',
            'git@host:-r',
            'git@host:',
            'git@host',
            'host:path',
            'C:\\repo',
            'relative/repo',
            '../repo',
            "https://host/a\nb",
            "https://host/r\n",
            "https://host/a\u{a0}b",
            "https://host/\xff",
            '/srv/repo',
            'file:///srv/repo',
        ]);
    }

    #[DataProvider('unsafeUrls')]
    public function test_rejects_unsafe_urls(string $url): void
    {
        $this->expectException(GitException::class);
        $this->expectExceptionMessageMatches('/\Ainvalid input: /');
        Access::check($url, false);
    }

    #[TestWith(['/srv/repo'])]
    #[TestWith(['file:///srv/repo'])]
    public function test_local_is_opt_in(string $url): void
    {
        $this->assertSame('file', Access::check($url, true)->protocol);
    }

    #[TestWith(['srv/repo'])]
    #[TestWith(['file://srv/repo'])]
    #[TestWith(['ext::id'])]
    #[TestWith(["/srv/repo\n"])]
    public function test_local_must_be_absolute(string $url): void
    {
        $this->expectException(GitException::class);
        Access::check($url, true);
    }
}
