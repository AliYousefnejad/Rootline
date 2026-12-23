<?php

namespace Tests\Unit\Git;

use App\Modules\Git\GitHost;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class GitHostTest extends TestCase
{
    private const string SHA = '0123456789abcdef0123456789abcdef01234567';

    public function test_parses_names(): void
    {
        $this->assertSame(GitHost::Github, GitHost::parse(' GitHub '));
        $this->assertSame(GitHost::Gitlab, GitHost::parse('gitlab'));
        $this->assertSame(GitHost::Plain, GitHost::parse('plain'));
        $this->assertNull(GitHost::parse('svn'));
    }

    #[TestWith([GitHost::Github, 'https://github.com/o/r.git', 'https://github.com/o/r'])]
    #[TestWith([GitHost::Github, 'git@github.com:o/r.git', 'https://github.com/o/r'])]
    #[TestWith([GitHost::Github, 'ssh://git@ssh.github.com:443/o/r.git', 'https://github.com/o/r'])]
    #[TestWith([GitHost::Github, 'https://github.com/o/a%20b', 'https://github.com/o/a%20b'])]
    #[TestWith([GitHost::Gitlab, 'ssh://git@git.acme.io:2222/a/b/r.git/', 'https://git.acme.io/a/b/r/-'])]
    #[TestWith([GitHost::Gitlab, 'git@git.acme.io:a/b/r', 'https://git.acme.io/a/b/r/-'])]
    #[TestWith([GitHost::Gitlab, 'https://git.acme.io:8443/a/r', 'https://git.acme.io:8443/a/r/-'])]
    #[TestWith([GitHost::Gitlab, 'http://localhost:8080/a/r.git', 'http://localhost:8080/a/r/-'])]
    public function test_commit_links(GitHost $host, string $repo, string $base): void
    {
        $this->assertSame("{$base}/commit/".self::SHA, $host->commitUrl($repo, self::SHA));
    }

    public function test_line_links(): void
    {
        $sha = self::SHA;
        $this->assertSame(
            "https://github.com/o/r/blob/{$sha}/app/%5Bid%5D/a%20b%231%252F.ts#L7",
            GitHost::Github->lineUrl('git@github.com:o/r.git', $sha, 'app/[id]/a b#1%2F.ts', 7),
        );
        $this->assertSame(
            "https://gitlab.com/g/s/r/-/blob/{$sha}/src/%C3%BC.php#L1",
            GitHost::Gitlab->lineUrl('https://gitlab.com/g/s/r.git', $sha, 'src/ü.php', 0),
        );
    }

    public function test_no_links(): void
    {
        $repo = 'https://github.com/o/r';
        $this->assertNull(GitHost::Plain->commitUrl($repo, self::SHA));
        $this->assertNull(GitHost::Plain->lineUrl($repo, self::SHA, 'a', 1));
        foreach (['javascript:alert(1)', 'https://u:secret@github.com/o/r', 'https://github.com/a/../b', '/srv/r', ''] as $bad) {
            $this->assertNull(GitHost::Github->commitUrl($bad, self::SHA), $bad);
        }
        $this->assertNull(GitHost::Github->commitUrl($repo, 'main'));
        $this->assertNull(GitHost::Github->lineUrl($repo, self::SHA, '../a', 1));
    }
}
