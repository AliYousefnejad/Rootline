<?php

namespace App\Modules\Git;

/**
 * The files of one commit, read straight from git. Nothing is checked out, so a link inside the
 * repository can never lead to a file of this machine.
 */
final readonly class Snapshot
{
    private const int MAX_FILE = 512 * 1024;

    private const int MAX_LIST = 32 * 1024 * 1024;

    /** @param array<string, string> $modes Mode by path, for every entry that is not a folder. */
    private function __construct(private string $repo, public string $sha, private array $modes) {}

    /** @internal Use Mirrors::snapshot(). */
    public static function open(string $repo, string $sha): self
    {
        $tree = GitCommand::inRepo($repo)
            ->success(['ls-tree', '-r', '-z', '--full-tree', '--end-of-options', $sha], self::MAX_LIST);
        $modes = [];
        foreach (explode("\0", $tree) as $record) {
            if (preg_match('/\A(\d+) \w+ [0-9a-f]+\t(.+)\z/s', $record, $m)) {
                $modes[$m[2]] = $m[1];
            }
        }

        return new self($repo, $sha, $modes);
    }

    /** @return list<string> */
    public function files(): array
    {
        return array_values(array_filter(
            array_map(strval(...), array_keys($this->modes)),
            fn (string $path) => $this->isFile($path) && Validate::isPath($path),
        ));
    }

    public function isFile(string $path): bool
    {
        return str_starts_with($this->modes[$path] ?? '', '100');
    }

    /** Null if there is no such text file, or it is too large. */
    public function read(string $path): ?string
    {
        if (! Validate::isPath($path) || ! $this->isFile($path)) {
            return null;
        }
        $output = GitCommand::inRepo($this->repo)
            ->output(['cat-file', 'blob', "{$this->sha}:{$path}"], self::MAX_FILE);
        $isText = ! str_contains($output->stdout, "\0") && mb_check_encoding($output->stdout, 'UTF-8');

        return $output->code === 0 && ! $output->truncated && $isText ? $output->stdout : null;
    }

    /** @return list<string> Text files that contain an exact text. */
    public function filesWith(string $text): array
    {
        $output = GitCommand::inRepo($this->repo)
            ->output(['grep', '-l', '-z', '-I', '-F', '-e', $text, '--end-of-options', $this->sha], 1024 * 1024);

        return array_values(array_map(
            fn (string $name) => substr($name, strlen($this->sha) + 1),
            array_filter(explode("\0", $output->stdout)),
        ));
    }

    /** Whether a commit may create or change this path: not a link, and not below a link or file. */
    public function isWritable(string $path): bool
    {
        if (! Validate::isPath($path) || (isset($this->modes[$path]) && ! $this->isFile($path))) {
            return false;
        }
        for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
            if (isset($this->modes[$parent])) {
                return false;
            }
        }

        return true;
    }

    /** Writes all files into an empty folder. */
    public function export(string $folder): void
    {
        $this->withIndex(function (array $env) use ($folder) {
            GitCommand::inRepo($this->repo)->with($env + ['GIT_WORK_TREE' => $folder])->timeout(GitCommand::NETWORK_TIMEOUT)
                ->success(['checkout-index', '--all']);
        });
    }

    /**
     * Creates a commit on top of this one and returns its SHA. It stays local until it is pushed.
     *
     * @param  array<string, string>  $changes  New content by path.
     */
    public function commit(array $changes, string $message, string $author): string
    {
        return $this->withIndex(function (array $env) use ($changes, $message, $author) {
            foreach ($changes as $path => $content) {
                if (! $this->isWritable((string) $path)) {
                    throw new GitException('invalid input: this path cannot be changed');
                }
                $blob = trim(GitCommand::inRepo($this->repo)->input($content)->success(['hash-object', '-w', '--stdin']));
                $mode = $this->modes[$path] ?? '100644';
                GitCommand::inRepo($this->repo)->with($env)
                    ->success(['update-index', '--add', '--cacheinfo', "{$mode},{$blob},{$path}"]);
            }
            $tree = trim(GitCommand::inRepo($this->repo)->with($env)->success(['write-tree']));
            [$name, $email] = [$author, 'rootline@localhost'];

            return trim(GitCommand::inRepo($this->repo)
                ->with(['GIT_AUTHOR_NAME' => $name, 'GIT_AUTHOR_EMAIL' => $email, 'GIT_COMMITTER_NAME' => $name, 'GIT_COMMITTER_EMAIL' => $email])
                ->input($message)
                ->success(['commit-tree', $tree, '-p', $this->sha]));
        });
    }

    /** What a commit changed, for people to read. */
    public function diff(string $sha): string
    {
        Validate::fullSha($sha);

        return Text::utf8(GitCommand::inRepo($this->repo)
            ->output(['diff', '--no-color', '--no-ext-diff', '--no-textconv', '--end-of-options', $this->sha, $sha], 200 * 1024)->stdout);
    }

    /** A private index, so nothing in the mirror changes. */
    private function withIndex(callable $use): mixed
    {
        $file = tempnam(sys_get_temp_dir(), 'rootline-index-');
        unlink($file); // git refuses an empty file, but creates a missing one
        try {
            $env = ['GIT_INDEX_FILE' => $file];
            GitCommand::inRepo($this->repo)->with($env)->success(['read-tree', $this->sha]);

            return $use($env);
        } finally {
            @unlink($file);
        }
    }
}
