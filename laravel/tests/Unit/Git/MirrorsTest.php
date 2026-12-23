<?php

namespace Tests\Unit\Git;

use App\Modules\Git\Credential;
use App\Modules\Git\GitException;
use App\Modules\Git\Mirrors;
use Closure;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Runs against real repositories made with the git binary. */
class MirrorsTest extends TestCase
{
    private const string TOKEN = 's3cr3t\'$(id)"tok en';

    private string $dir;

    private string $repo;

    private Mirrors $mirrors;

    /** @var list<Process> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/rootline-git-'.bin2hex(random_bytes(6));
        $this->repo = "{$this->dir}/repo";
        mkdir($this->repo, recursive: true);
        $this->mirrors = new Mirrors("{$this->dir}/mirrors", allowLocal: true);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(0);
        }
        (new Filesystem)->deleteDirectory($this->dir);
    }

    private function git(array $args, int $seconds = 1_700_000_000): string
    {
        return trim((new Process(['git', ...$args], $this->repo, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Ada | Lovelace',
            'GIT_AUTHOR_EMAIL' => 'ada@example.com',
            'GIT_AUTHOR_DATE' => "{$seconds} +0200",
            'GIT_COMMITTER_NAME' => 'Bot',
            'GIT_COMMITTER_EMAIL' => 'bot@example.com',
            'GIT_COMMITTER_DATE' => "{$seconds} +0200",
        ]))->mustRun()->getOutput());
    }

    private function init(string $format = 'sha1'): void
    {
        $this->git(['init', '-q', '-b', 'main', "--object-format={$format}"]);
    }

    private function commit(string $path, string $content, string $subject, int $seconds = 1_700_000_000): string
    {
        @mkdir(dirname("{$this->repo}/{$path}"), recursive: true);
        file_put_contents("{$this->repo}/{$path}", $content);
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', $subject], $seconds);

        return $this->git(['rev-parse', 'HEAD']);
    }

    private function sync(): void
    {
        $this->mirrors->sync('shop', $this->repo);
    }

    private function assertFails(string $prefix, Closure $call): GitException
    {
        try {
            $call();
        } catch (GitException $e) {
            $this->assertStringStartsWith($prefix, $e->getMessage());

            return $e;
        }
        $this->fail("expected '{$prefix}'");
    }

    private function assertNoTemp(): void
    {
        $this->assertSame([], glob("{$this->dir}/mirrors/.tmp-*"));
    }

    #[TestWith(['sha1', 40])]
    #[TestWith(['sha256', 64])]
    public function test_reads_code(string $format, int $length): void
    {
        $this->init($format);
        $first = $this->commit('app/Foo.php', "one\ntwo\nthree\n", 'Add: a | "b"', 1_700_000_000);
        $other = $this->commit('README.md', "hi\n", 'Docs', 1_700_000_100);
        $last = $this->commit('app/Foo.php', "one\n2\nthree\n", 'Change two', 1_700_000_200);
        $this->git(['tag', '-a', 'v1.0', '-m', 'release', $first]);
        $this->git(['branch', 'feature/x', $other]);
        $this->sync();
        $m = $this->mirrors;
        $this->assertSame($length, strlen($first));

        foreach ([
            [$last, $last],
            [substr($last, 0, 8), $last],
            [strtoupper($last), $last],
            ['main', $last],
            ['feature/x', $other],
            ['v1.0', $first],
            ["shop@{$first}", $first],
            ['app-'.substr($first, 0, 10), $first],
            ['nope', null],
            ['HEAD', null],
            [str_repeat('0', 40), null],
            [str_repeat('0', 64), null],
            ['shop@1.2.3', null],
            ['releaseabcdef1', null],
        ] as [$rev, $expected]) {
            $this->assertSame($expected, $m->resolve('shop', $rev), $rev);
        }

        $this->assertSame('app/Foo.php', $m->findPath('shop', $last, '/var/www/html/releases/7/app/Foo.php'));

        $this->assertSame([
            ['number' => 1, 'text' => 'one'],
            ['number' => 2, 'text' => 'two'],
            ['number' => 3, 'text' => 'three'],
        ], $m->lines('shop', $first, 'app/Foo.php', 2, 1));
        $this->assertSame([['number' => 2, 'text' => '2']], $m->lines('shop', $last, 'app/Foo.php', 2, 0));
        foreach ([['app/Foo.php', 4], ['missing', 1], ['app', 1]] as [$path, $line]) {
            $this->assertSame([], $m->lines('shop', $last, $path, $line, 1), $path);
        }

        $commits = $m->recentCommits('shop', $last, 'app/Foo.php', 10);
        $this->assertSame([$last, $first], array_column($commits, 'sha'));
        $this->assertSame([
            'sha' => $first,
            'author' => 'Ada | Lovelace',
            'date' => '2023-11-14T22:13:20Z',
            'subject' => 'Add: a | "b"',
        ], $commits[1]);
        $this->assertCount(1, $m->recentCommits('shop', $last, 'app/Foo.php', 1));
        $this->assertCount(0, $m->recentCommits('shop', $last, 'app/Foo.php', -1));
        $this->assertCount(1, $m->recentCommits('shop', $first, 'app/Foo.php', 9));
        $this->assertSame([], $m->recentCommits('shop', $last, 'missing', 9));

        $this->assertTrue($m->contains('shop', $last, $first));
        $this->assertFalse($m->contains('shop', $first, $last));
        $unknown = str_repeat('1', $length);
        $this->assertNull($m->contains('shop', $last, $unknown));
        $this->assertNull($m->contains('shop', $unknown, $last));
    }

    public function test_unusual_files(): void
    {
        $this->init();
        symlink('/etc/passwd', "{$this->repo}/link");
        file_put_contents("{$this->repo}/b*.txt", "star\n");
        file_put_contents("{$this->repo}/bin", "\x7fELF\0\0");
        file_put_contents("{$this->repo}/big", str_repeat("0123456789\n", 600_000));
        $sha = $this->commit('bcd.txt', "plain\n", 'Files');
        $blob = $this->git(['rev-parse', 'HEAD:bcd.txt']);
        $this->sync();

        $text = fn (string $path, int $line) => array_column($this->mirrors->lines('shop', $sha, $path, $line, 0), 'text');
        $this->assertSame(['star'], $text('b*.txt', 1));
        $this->assertSame(['0123456789'], $text('big', 100));
        $this->assertSame([], $text('big', 599_999), 'past the size limit');
        $this->assertSame([], $text('bin', 1));
        $this->assertSame([], $text('link', 1));
        $this->assertNull($this->mirrors->findPath('shop', $sha, '/srv/link'));
        // An object id that is not a commit is unknown, not a failure.
        $this->assertNull($this->mirrors->resolve('shop', $blob));
        $this->assertNull($this->mirrors->resolve('shop', substr($blob, 0, 12)));
    }

    public function test_finds_paths_in_a_long_file_list(): void
    {
        $this->init();
        foreach (range(1, 3000) as $i) {
            touch("{$this->repo}/a-file-with-a-rather-long-name-to-fill-the-pipe-{$i}.txt");
        }
        $sha = $this->commit('src/last.php', "x\n", 'Many');
        $this->sync();
        $find = fn (string $path) => $this->mirrors->findPath('shop', $sha, $path);
        $this->assertSame('src/last.php', $find('/srv/src/last.php'));
        foreach (range(1, 3000, 500) as $i) {
            $name = "a-file-with-a-rather-long-name-to-fill-the-pipe-{$i}.txt";
            $this->assertSame($name, $find("/srv/{$name}"));
        }
    }

    public function test_updates_and_prunes(): void
    {
        $this->init();
        $m = $this->mirrors;
        $first = $this->commit('a', "1\n", 'One', 1_700_000_000);
        $this->git(['branch', 'old']);
        $this->sync();
        $this->assertSame($first, $m->resolve('shop', 'old'));

        $second = $this->commit('a', "2\n", 'Two', 1_700_000_100);
        $this->git(['branch', '-D', 'old']);
        $this->git(['tag', 'v2']);
        $this->assertSame($first, $m->resolve('shop', 'main'));
        $this->sync();
        $this->assertSame($second, $m->resolve('shop', 'main'));
        $this->assertSame($second, $m->resolve('shop', 'v2'));
        $this->assertNull($m->resolve('shop', 'old'));

        // A moved repository keeps its mirror and gets the new URL.
        rename($this->repo, "{$this->dir}/moved");
        $this->assertFails('git failed: ', $this->sync(...));
        $url = "file://{$this->dir}/moved";
        $m->sync('shop', $url);
        $this->assertStringContainsString($url, file_get_contents("{$this->dir}/mirrors/shop.git/config"));
        $this->assertSame($second, $m->resolve('shop', 'main'));
    }

    public function test_parallel_syncs(): void
    {
        $this->init();
        $sha = $this->commit('a', "1\n", 'One');
        $code = 'require $argv[1]; (new App\Modules\Git\Mirrors($argv[2], true))->sync("shop", $argv[3]);';
        $syncs = array_map(function () use ($code) {
            $process = new Process([
                PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3).'/vendor/autoload.php', "{$this->dir}/mirrors", $this->repo,
            ]);
            $process->start();

            return $process;
        }, range(1, 4));
        foreach ($syncs as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }
        $this->assertSame($sha, $this->mirrors->resolve('shop', 'main'));
        $this->assertNoTemp();
    }

    public function test_recovers_from_killed_git(): void
    {
        $this->init();
        $this->commit('a', "1\n", 'One', 1_700_000_000);
        $this->sync();
        $sha = $this->commit('a', "2\n", 'Two', 1_700_000_100);
        $lock = "{$this->dir}/mirrors/shop.git/refs/heads/main.lock";
        @mkdir(dirname($lock), recursive: true);
        touch($lock);
        // A fresh lock may belong to a running git, so it is left alone.
        $this->assertFails('git failed: ', $this->sync(...));
        touch($lock, time() - 3600);
        $this->sync();
        $this->assertSame($sha, $this->mirrors->resolve('shop', 'main'));
    }

    public function test_removes_only_stale_clones(): void
    {
        $this->init();
        $this->commit('a', "1\n", 'One');
        mkdir($old = "{$this->dir}/mirrors/.tmp-shop-1-0/objects", recursive: true);
        mkdir($new = "{$this->dir}/mirrors/.tmp-other-1-0");
        touch(dirname($old), time() - 3600);
        $this->sync();
        $this->assertDirectoryDoesNotExist(dirname($old));
        $this->assertDirectoryExists($new);
    }

    public function test_failed_clone_leaves_nothing(): void
    {
        $this->assertFails('git failed: ', fn () => $this->mirrors->sync('shop', "{$this->dir}/missing"));
        $this->assertDirectoryDoesNotExist("{$this->dir}/mirrors/shop.git");
        $this->assertNoTemp();
        $this->assertFails('git failed: ', fn () => $this->mirrors->resolve('shop', 'main'));
    }

    public function test_rejects_unsafe_input(): void
    {
        $this->init();
        $sha = $this->commit('a', "1\n", 'One');
        $this->sync();
        $m = $this->mirrors;
        $invalid = fn (Closure $call) => $this->assertFails('invalid input: ', $call);

        $invalid(fn () => (new Mirrors("{$this->dir}/strict"))->sync('shop', $this->repo));
        $invalid(fn () => $m->sync('../x', $this->repo));
        $invalid(fn () => $m->sync('shop', 'ext::sh -c id'));
        foreach (['--all', 'main..x', 'main@{0}', 'main:a', 'main^', "main\n"] as $rev) {
            $invalid(fn () => $m->resolve('shop', $rev));
        }
        foreach (['../a', '/a', '-a', "a\0b"] as $path) {
            $invalid(fn () => $m->lines('shop', $sha, $path, 1, 1));
            $invalid(fn () => $m->recentCommits('shop', $sha, $path, 1));
        }
        foreach (['main', substr($sha, 0, 10), '--output=x', "{$sha}\n"] as $bad) {
            $invalid(fn () => $m->lines('shop', $bad, 'a', 1, 1));
            $invalid(fn () => $m->findPath('shop', $bad, 'a'));
            $invalid(fn () => $m->recentCommits('shop', $bad, 'a', 1));
            $invalid(fn () => $m->contains('shop', $bad, $sha));
            $invalid(fn () => $m->contains('shop', $sha, $bad));
        }
    }

    /**
     * A server that asks for a login, then gives one reply. It records the login of every request.
     *
     * @return array{string, Closure(): list<?string>}
     */
    private function serve(int $status, string $location = ''): array
    {
        $id = count($this->servers);
        $log = "{$this->dir}/requests-{$id}";
        $router = "{$this->dir}/router-{$id}.php";
        file_put_contents($router, '<?php [$log, $status, $location, $token] = '.var_export([$log, $status, $location, self::TOKEN], true).';
            $user = $_SERVER["PHP_AUTH_USER"] ?? null;
            $login = $user === null ? null : $user.":".$_SERVER["PHP_AUTH_PW"];
            file_put_contents($log, json_encode($login)."\n", FILE_APPEND);
            header("Content-Type: text/plain");
            if ($login === null) {
                header("WWW-Authenticate: Basic realm=\"x\"");
                http_response_code(401);
            } else {
                $location === "" || header("Location: $location");
                http_response_code($status);
            }
            echo $token;');
        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', $router], $this->dir);
        $this->servers[] = $server;
        $server->start();
        $origin = null;
        $server->waitUntil(function (string $type, string $line) use (&$origin) {
            preg_match('~\((http://127\.0\.0\.1:\d+)\) started~', $line, $match);

            return ($origin = $match[1] ?? null) !== null;
        });
        $this->assertNotNull($origin, 'the server did not start');

        return [$origin, fn () => array_map(json_decode(...), file($log))];
    }

    public function test_token_is_sent_but_never_shown(): void
    {
        $credential = new Credential('reader', self::TOKEN);
        // The server also echoes the token in its error message.
        [$origin, $logins] = $this->serve(403);
        $error = $this->assertFails('git failed: ', fn () => $this->mirrors->sync('shop', "{$origin}/r", $credential));
        $this->assertContains('reader:'.self::TOKEN, $logins());
        $this->assertStringContainsString('[redacted]', $error->getMessage());
        ob_start();
        var_dump($error, $credential);
        $this->assertStringNotContainsString('s3cr3t', ob_get_clean().$error);
        $this->assertNoTemp();

        [$origin, $logins] = $this->serve(403);
        $this->assertFails('git failed: ', fn () => $this->mirrors->sync('shop', "{$origin}/r"));
        $this->assertSame([null], array_values(array_unique($logins())));
    }

    public function test_token_stays_with_its_origin(): void
    {
        [$other, $otherLogins] = $this->serve(403);
        [$origin, $logins] = $this->serve(302, "{$other}/r/info/refs?service=git-upload-pack");
        $this->assertFails('git failed: ', fn () => $this->mirrors->sync('shop', "{$origin}/r", new Credential('reader', self::TOKEN)));
        $this->assertContains('reader:'.self::TOKEN, $logins());
        $this->assertSame([null], array_values(array_unique($otherLogins())), 'followed the redirect without a login');
    }

    #[TestWith([''])]
    #[TestWith(["a\nb"])]
    public function test_credential_must_be_printable(string $token): void
    {
        $this->assertFails('invalid input: ', fn () => $this->mirrors->sync('shop', 'https://example.invalid/r', new Credential('u', $token)));
    }
}
