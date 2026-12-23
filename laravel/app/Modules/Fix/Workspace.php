<?php

namespace App\Modules\Fix;

use App\Modules\Git\Snapshot;
use Symfony\Component\Process\Process;

/** The project at one commit, ready to run its tests again and again with different changes. */
final class Workspace
{
    private readonly string $folder;

    private readonly string $prepared;

    /** Downloads the dependencies. The only step with network, and it runs before the AI does anything. */
    public function __construct(
        Snapshot $snapshot,
        private readonly Sandbox $sandbox,
        ?string $setup,
        private readonly string $test,
    ) {
        $this->folder = sys_get_temp_dir().'/rootline-fix-'.bin2hex(random_bytes(8));
        mkdir($this->folder, 0700);
        $this->prepared = "{$this->folder}/prepared";
        mkdir($this->prepared);
        $snapshot->export($this->prepared);
        if (filled($setup)) {
            $result = $sandbox->run($this->prepared, $setup, network: true);
            if (! $result->passed()) {
                throw new SandboxException('The setup command failed: '.mb_substr(trim($result->output), -500));
            }
        }
    }

    /** @param array<string, string> $changes New content by path. */
    public function test(array $changes = []): RunResult
    {
        $run = "{$this->folder}/run";
        $patch = "{$this->folder}/patch";
        // -a keeps links as links, so nothing outside the folder is read.
        (new Process(['cp', '-a', '--reflink=auto', $this->prepared, $run], null, null, null, 300))->mustRun();
        mkdir($patch);
        foreach ($changes as $path => $content) {
            // $patch is new and ours alone, so there are no links to follow in here.
            is_dir(dirname("{$patch}/{$path}")) || mkdir(dirname("{$patch}/{$path}"), recursive: true);
            file_put_contents("{$patch}/{$path}", $content);
        }
        try {
            return $this->sandbox->run($run, $this->test, patch: $changes === [] ? null : $patch);
        } finally {
            self::remove($run);
            self::remove($patch);
        }
    }

    public function __destruct()
    {
        self::remove($this->folder);
    }

    /** `rm` does not follow links. */
    private static function remove(string $folder): void
    {
        (new Process(['chmod', '-R', 'u+rwX', $folder]))->run();
        (new Process(['rm', '-rf', $folder], null, null, null, 300))->run();
    }
}
