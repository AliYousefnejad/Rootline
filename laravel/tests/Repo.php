<?php

namespace Tests;

use Symfony\Component\Process\Process;

/** A real git repository with one PHP file. */
final class Repo
{
    public const string FILE = 'app/Services/Payment.php';

    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir().'/rootline-'.bin2hex(random_bytes(6));
        mkdir($this->path);
        $this->git('init', '-q', '-b', 'main');
    }

    public function __destruct()
    {
        (new Process(['rm', '-rf', $this->path]))->run();
    }

    /** Commits a version of the file and returns the full SHA. */
    public function commit(string $marker): string
    {
        $file = $this->path.'/'.self::FILE;
        is_dir(dirname($file)) || mkdir(dirname($file), recursive: true);
        file_put_contents($file, implode('', array_map(fn (int $n) => "line {$n} {$marker}\n", range(1, 20))));
        $this->git('add', '.');
        $this->git('commit', '-q', '-m', $marker);

        return $this->git('rev-parse', 'HEAD');
    }

    private function git(string ...$args): string
    {
        $identity = ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false'];
        $process = new Process(['git', ...$identity, ...$args], $this->path, ['GIT_CONFIG_GLOBAL' => '/dev/null']);

        return trim($process->mustRun()->getOutput());
    }
}
