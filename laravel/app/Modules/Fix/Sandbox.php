<?php

namespace App\Modules\Fix;

/** Runs commands of a project where they can do no harm. */
interface Sandbox
{
    /**
     * Runs a shell command in $folder, which it may change. With $patch, the files of that folder
     * are copied over it first.
     *
     * @throws SandboxException when the command could not be started
     */
    public function run(string $folder, string $command, bool $network = false, ?string $patch = null): RunResult;
}
