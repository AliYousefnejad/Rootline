<?php

namespace Tests;

use Symfony\Component\Process\Process;

/** A tiny PHP project with a bug, its own test runner, and a bare repository to push to. */
final class Shop
{
    public const string CODE = "<?php\n\nfunction total(array \$items): int\n{\n    \$sum = 0;\n    foreach (\$items as \$item) {\n        \$sum += \$item['price'] * \$item['count'];\n    }\n\n    return \$sum;\n}\n";

    public const string FIXED = "<?php\n\nfunction total(array \$items): int\n{\n    \$sum = 0;\n    foreach (\$items as \$item) {\n        \$sum += \$item['price'] * (\$item['count'] ?? 1);\n    }\n\n    return \$sum;\n}\n";

    public const string NEW_TEST = "<?php\n\nrequire_once __DIR__.'/../app/total.php';\ncheck(total([['price' => 5]]) === 5);\n";

    private const string RUNNER = "<?php\n\nset_error_handler(fn (\$n, \$m) => throw new ErrorException(\$m));\nfunction check(bool \$ok): void\n{\n    \$ok || throw new Exception('check failed');\n}\nforeach (glob(__DIR__.'/tests/*Test.php') as \$file) {\n    require \$file;\n}\necho 'ok';\n";

    private const string OLD_TEST = "<?php\n\nrequire_once __DIR__.'/../app/total.php';\ncheck(total([['price' => 5, 'count' => 2]]) === 10);\n";

    public readonly string $path;

    public readonly string $sha;

    public function __construct()
    {
        $this->path = sys_get_temp_dir().'/rootline-shop-'.bin2hex(random_bytes(6));
        $work = "{$this->path}-work";
        mkdir("{$work}/app", recursive: true);
        mkdir("{$work}/tests");
        file_put_contents("{$work}/app/total.php", self::CODE);
        file_put_contents("{$work}/run.php", self::RUNNER);
        file_put_contents("{$work}/tests/TotalTest.php", self::OLD_TEST);
        file_put_contents("{$work}/.env", 'KEY=very-secret-value');
        symlink('/etc', "{$work}/link");
        $this->git($work, 'init', '-q', '-b', 'main');
        $this->git($work, 'add', '-f', '.');
        $this->git($work, 'commit', '-q', '-m', 'start');
        $this->git($work, 'clone', '-q', '--bare', $work, $this->path);
        $this->sha = $this->git($this->path, 'rev-parse', 'main');
        (new Process(['rm', '-rf', $work]))->run();
    }

    public function git(string $folder, string ...$args): string
    {
        $identity = ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false'];

        return trim((new Process(['git', ...$identity, ...$args], $folder, ['GIT_CONFIG_GLOBAL' => '/dev/null']))->mustRun()->getOutput());
    }

    public function __destruct()
    {
        (new Process(['rm', '-rf', $this->path]))->run();
    }
}
