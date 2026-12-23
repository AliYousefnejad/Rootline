<?php

namespace Tests;

use App\Modules\Fix\RunResult;
use App\Modules\Fix\Sandbox;
use Symfony\Component\Process\Process;

/** Runs commands without a container. Only for the harmless sample project of the tests. */
final class LocalSandbox implements Sandbox
{
    public function run(string $folder, string $command, bool $network = false, ?string $patch = null): RunResult
    {
        if ($patch !== null) {
            (new Process(['cp', '-R', "{$patch}/.", $folder]))->mustRun();
        }
        $process = Process::fromShellCommandline($command, $folder, ['PHP' => PHP_BINARY]);
        $code = $process->run();

        return new RunResult($code, $process->getOutput().$process->getErrorOutput());
    }
}
