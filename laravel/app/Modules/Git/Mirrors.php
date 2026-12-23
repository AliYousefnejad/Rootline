<?php

namespace App\Modules\Git;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SensitiveParameter;
use UnexpectedValueException;

/**
 * Bare mirrors of project repositories, one folder per key, under `$root`.
 * Call `sync` first; the other methods never use the network.
 */
final class Mirrors
{
    /** Room for the file list of a very large repository. */
    private const int TREE_LIMIT = 128 * 1024 * 1024;

    private const int MAX_COMMITS = 1000;

    /** Seconds. Longer than any git command may run, so what is older has no owner. */
    private const int STALE = 15 * 60;

    private const string TEMP_PREFIX = '.tmp-';

    /** `$allowLocal` also accepts `file://` URLs and absolute paths. For tests and development. */
    public function __construct(
        private string $root,
        private bool $allowLocal = false,
        private LoggerInterface $log = new NullLogger,
    ) {}

    /** Clones the repository, or fetches changes if the mirror exists. */
    public function sync(string $key, string $url, #[SensitiveParameter] ?Credential $credential = null): void
    {
        $repo = $this->path($key);
        $access = Access::check($url, $this->allowLocal);
        $root = dirname($repo);
        if (! is_dir($root) && ! @mkdir($root, recursive: true) && ! is_dir($root)) {
            throw new GitException('git failed: cannot create the mirror folder');
        }
        $lock = $this->lock("{$root}/{$key}.lock");
        try {
            if (self::exists($repo)) {
                $this->fetch($key, $repo, $url, $access, $credential);
            } else {
                $this->clone($key, $repo, $url, $access, $credential);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Full commit SHA of a commit id, tag, branch or release name, null if unknown.
     * For releases such as `package@<sha>` and `app-<sha>` the trailing SHA is used.
     */
    public function resolve(string $key, string $rev): ?string
    {
        Validate::rev($rev);
        $repo = $this->existing($key);

        return (Validate::isHex($rev) ? self::commit($repo, $rev) : null)
            ?? self::commit($repo, "refs/tags/{$rev}")
            ?? self::commit($repo, "refs/heads/{$rev}")
            ?? (preg_match('/[^a-zA-Z0-9]([0-9a-fA-F]{7,64})\z/', $rev, $match) ? self::commit($repo, $match[1]) : null);
    }

    /**
     * The tracked file that best matches a path from a stack trace, which often
     * starts with a deploy folder. Null if nothing matches or the match is ambiguous.
     */
    public function findPath(string $key, string $sha, string $reported): ?string
    {
        Validate::fullSha($sha);
        $matcher = new PathMatcher($reported);
        $rest = '';
        // Handled in parts, because the whole list may not fit in the memory limit of PHP.
        GitCommand::inRepo($this->existing($key))->success(
            ['ls-tree', '-r', '-z', '--full-tree', '--end-of-options', $sha],
            self::TREE_LIMIT,
            function (string $data) use ($matcher, &$rest): void {
                $records = explode("\0", $rest.$data);
                $rest = array_pop($records);
                foreach ($records as $record) {
                    if ($file = self::parseFile($record)) {
                        $matcher->add($file[1]);
                    }
                }
            },
        );

        return $matcher->result();
    }

    /**
     * The code around `$line`. Empty if the file is missing or binary, or the line
     * is out of range.
     *
     * @return list<array{number: int, text: string}>
     */
    public function lines(string $key, string $sha, string $path, int $line, int $context): array
    {
        Validate::fullSha($sha);
        Validate::path($path);
        $repo = $this->existing($key);
        $entry = GitCommand::inRepo($repo)
            ->success(['ls-tree', '-z', '--full-tree', '--end-of-options', $sha, '--', $path]);
        $file = self::parseFile(explode("\0", $entry, 2)[0]);
        if ($file === null) {
            return [];
        }
        $output = GitCommand::inRepo($repo)->output(['cat-file', '--end-of-options', 'blob', $file[0]]);
        if (! $output->truncated && $output->code !== 0) {
            throw $output->toException();
        }

        return Text::lines($output->stdout, $output->truncated, $line, $context);
    }

    /**
     * Commits that changed `$path`, newest first, starting at `$sha`. The date is when the
     * commit was applied (committer date), which is the order git lists them in.
     *
     * @return list<array{sha: string, author: string, date: string, subject: string}>
     */
    public function recentCommits(string $key, string $sha, string $path, int $limit): array
    {
        Validate::fullSha($sha);
        Validate::path($path);
        $limit = max(0, min($limit, self::MAX_COMMITS));
        $log = GitCommand::inRepo($this->existing($key))->success([
            'log', '-z', '--no-color', '--format=%H%x00%ct%x00%an%x00%s', "--max-count={$limit}",
            '--end-of-options', $sha, '--', $path,
        ]);
        if ($log === '') {
            return [];
        }

        // NUL separated fields, with one more NUL at the end. Git does not allow NUL inside any of them.
        $fields = explode("\0", Text::utf8($log));
        if (array_pop($fields) !== '' || count($fields) % 4 !== 0) {
            throw new GitException('git failed: unexpected log output');
        }

        return array_map(function (array $record) {
            [$sha, $seconds, $author, $subject] = $record;
            if (! preg_match('/\A-?\d{1,12}\z/', $seconds)) {
                throw new GitException('git failed: unexpected log output');
            }

            return [
                'sha' => $sha,
                'author' => $author,
                'date' => gmdate('Y-m-d\TH:i:s\Z', (int) $seconds),
                'subject' => $subject,
            ];
        }, array_chunk($fields, 4));
    }

    /** The files of a commit. */
    public function snapshot(string $key, string $sha): Snapshot
    {
        Validate::fullSha($sha);

        return Snapshot::open($this->existing($key), $sha);
    }

    /** The branch that new clones start on. */
    public function defaultBranch(string $key): string
    {
        $ref = trim(GitCommand::inRepo($this->existing($key))->success(['symbolic-ref', 'HEAD']));

        return str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : 'main';
    }

    /**
     * Publishes a commit as a new branch. Only names below `rootline/` are allowed and nothing is
     * forced, so an existing branch can never be changed or lost.
     */
    public function push(string $key, string $url, string $sha, string $branch, #[SensitiveParameter] ?Credential $credential): void
    {
        Validate::fullSha($sha);
        if (! preg_match('~\Arootline/[a-z0-9-]{1,100}\z~', $branch)) {
            throw new GitException('invalid input: not a Rootline branch');
        }
        GitCommand::inRepo($this->existing($key))
            ->network(Access::check($url, $this->allowLocal), $credential)
            ->success(['push', '--quiet', '--end-of-options', $url, "{$sha}:refs/heads/{$branch}"]);
    }

    /** Whether the commit `$fix` is part of `$sha`. Null if either is unknown. */
    public function contains(string $key, string $sha, string $fix): ?bool
    {
        Validate::fullSha($sha);
        Validate::fullSha($fix);
        $repo = $this->existing($key);
        if (self::commit($repo, $sha) === null || self::commit($repo, $fix) === null) {
            return null;
        }
        $output = GitCommand::inRepo($repo)
            ->output(['merge-base', '--is-ancestor', '--end-of-options', $fix, $sha]);

        return match ($output->code) {
            0 => true,
            1 => false,
            default => throw $output->toException(),
        };
    }

    private function fetch(string $key, string $repo, string $url, Access $access, #[SensitiveParameter] ?Credential $credential): void
    {
        $this->removeStaleLocks($repo);
        $this->log->debug('fetching mirror', ['key' => $key]);
        GitCommand::inRepo($repo)->network($access, $credential)->success([
            'fetch', '--quiet', '--prune', '--no-tags', '--no-write-fetch-head', '--no-auto-maintenance',
            '--end-of-options', $url, '+refs/*:refs/*',
        ]);
        // The URL is stored only after it worked.
        GitCommand::inRepo($repo)->success(['config', 'remote.origin.url', $url]);
        try {
            GitCommand::inRepo($repo)->timeout(GitCommand::NETWORK_TIMEOUT)
                ->success(['maintenance', 'run', '--auto', '--quiet']);
        } catch (GitException $e) {
            $this->log->warning('mirror maintenance failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    private function clone(string $key, string $repo, string $url, Access $access, #[SensitiveParameter] ?Credential $credential): void
    {
        $root = dirname($repo);
        $this->removeStaleClones($root);
        $this->log->debug('cloning mirror', ['key' => $key]);
        $temp = $root.'/'.self::TEMP_PREFIX.$key.'-'.getmypid().'-'.bin2hex(random_bytes(4));
        try {
            (new GitCommand($root))->network($access, $credential)->success([
                'clone', '--quiet', '--mirror', '--no-local', '--template=', '--end-of-options', $url, $temp,
            ]);
            if (! @rename($temp, $repo)) {
                throw new GitException('git failed: cannot store the new mirror');
            }
        } catch (GitException $e) {
            self::removeFolder($temp);
            throw $e;
        }
    }

    private function path(string $key): string
    {
        Validate::key($key);
        $root = str_starts_with($this->root, '/') ? $this->root : getcwd().'/'.$this->root;

        return rtrim($root, '/')."/{$key}.git";
    }

    private function existing(string $key): string
    {
        $repo = $this->path($key);
        if (! self::exists("{$repo}/HEAD")) {
            throw new GitException('git failed: the repository has not been synced yet');
        }

        return $repo;
    }

    /** Resolves an already validated name to a commit. */
    private static function commit(string $repo, string $name): ?string
    {
        $output = GitCommand::inRepo($repo)
            ->output(['rev-parse', '--verify', '--quiet', '--end-of-options', "{$name}^{commit}"]);
        if ($output->code === 1) {
            return null;
        }
        if ($output->code !== 0) {
            throw $output->toException();
        }
        $sha = trim($output->stdout);
        if (! preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $sha)) {
            throw new GitException('git failed: unexpected rev-parse output');
        }

        return $sha;
    }

    /**
     * Object id and path of an `ls-tree` record. Null for folders, links and submodules,
     * and for paths the other methods would reject.
     *
     * @return ?array{string, string}
     */
    private static function parseFile(string $record): ?array
    {
        return preg_match('/\A100\d+ blob ([0-9a-f]+)\t(.+)\z/s', $record, $match) && Validate::isPath($match[2])
            ? [$match[1], $match[2]]
            : null;
    }

    /**
     * Waits for the lock of one mirror. It covers this process and others on the
     * machine, and the system releases it when its owner exits.
     *
     * @return resource
     */
    private function lock(string $path)
    {
        // `e` keeps the file out of child processes, which could hold the lock longer.
        $file = @fopen($path, 'ce');
        if ($file === false) {
            throw new GitException('git failed: cannot open the lock file');
        }
        $end = hrtime(true) + GitCommand::NETWORK_TIMEOUT * 1_000_000_000;
        while (! flock($file, LOCK_EX | LOCK_NB, $busy)) {
            if (! $busy) {
                throw new GitException('git failed: cannot lock the mirror');
            }
            if (hrtime(true) >= $end) {
                throw new GitException('git timed out');
            }
            usleep(100_000);
        }

        return $file;
    }

    /** Removes clones that were interrupted, for example by a restart. */
    private function removeStaleClones(string $root): void
    {
        foreach (@scandir($root) ?: [] as $name) {
            if (str_starts_with($name, self::TEMP_PREFIX) && self::isStale("{$root}/{$name}")) {
                self::removeFolder("{$root}/{$name}");
            }
        }
    }

    /** A killed git leaves `*.lock` files that would make every later fetch fail. */
    private function removeStaleLocks(string $repo): void
    {
        $locks = array_map(
            fn (string $name) => "{$repo}/{$name}",
            ['packed-refs.lock', 'config.lock', 'HEAD.lock', 'objects/maintenance.lock'],
        );
        try {
            $refs = new RecursiveDirectoryIterator("{$repo}/refs", FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($refs) as $file) {
                if ($file->getExtension() === 'lock') {
                    $locks[] = $file->getPathname();
                }
            }
        } catch (UnexpectedValueException) {
            throw new GitException('git failed: cannot read the mirror folder');
        }
        foreach ($locks as $path) {
            if (self::isStale($path)) {
                $this->log->warning('removing stale git lock', ['path' => $path]);
                @unlink($path);
            }
        }
    }

    private static function isStale(string $path): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat !== false && time() - $stat['mtime'] > self::STALE;
    }

    /** Long-running workers must not see a cached answer. */
    private static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return file_exists($path);
    }

    /** Best effort: a leftover is removed by a later clone. */
    private static function removeFolder(string $path): void
    {
        try {
            (new Filesystem)->deleteDirectory($path);
        } catch (UnexpectedValueException) {
            // Another process may remove it at the same time.
        }
    }
}
