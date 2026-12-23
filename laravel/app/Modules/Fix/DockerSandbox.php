<?php

namespace App\Modules\Fix;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** A throwaway container: no network unless asked, no secrets, no extra rights, limited resources. */
final readonly class DockerSandbox implements Sandbox
{
    private const int MAX_OUTPUT = 12_000;

    /** Docker's own exit codes for "could not run the container". */
    private const array NOT_STARTED = [125, 126, 127];

    public function __construct(private string $image, private int $timeout = 300, private string $docker = 'docker') {}

    public function run(string $folder, string $command, bool $network = false, ?string $patch = null): RunResult
    {
        $name = 'rootline-'.bin2hex(random_bytes(8));
        $process = new Process($this->arguments($name, $folder, $command, $network, $patch), null, self::environment(), null, $this->timeout);
        $output = '';
        try {
            $code = $process->disableOutput()->run(function (string $type, string $data) use (&$output) {
                // The end is where test tools print what went wrong.
                $output = substr($output.$data, -self::MAX_OUTPUT);
            });
        } catch (ProcessTimedOutException) {
            // Stopping the client does not stop the container.
            (new Process([$this->docker, 'kill', $name], null, self::environment(), null, 30))->run();
            $code = null;
        } catch (ExceptionInterface) {
            throw new SandboxException('Docker could not be started');
        }
        $output = mb_scrub($output, 'UTF-8');
        if (in_array($code, self::NOT_STARTED, true) && str_contains(strtolower($output), 'docker')) {
            throw new SandboxException('Docker could not run the container: '.mb_substr(trim($output), -300));
        }

        return new RunResult($code, $output);
    }

    /** @return list<string> */
    public function arguments(string $name, string $folder, string $command, bool $network, ?string $patch): array
    {
        return [
            $this->docker, 'run', '--rm', '--name', $name,
            ...($network ? [] : ['--network', 'none']),
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--memory', '2g', '--memory-swap', '2g', '--cpus', '2', '--pids-limit', '512',
            '--read-only', '--tmpfs', '/tmp:rw,exec,size=1g', '--env', 'HOME=/tmp', '--env', 'CI=true',
            // Files stay owned by the user running Rootline.
            '--user', getmyuid().':'.getmygid(),
            '--mount', "type=bind,source={$folder},target=/work", '--workdir', '/work',
            ...($patch === null ? [] : ['--mount', "type=bind,source={$patch},target=/patch,readonly"]),
            '--entrypoint', 'sh', $this->image, '-c',
            // Copied inside the container, because the project may have placed links in the folder.
            ($patch === null ? '' : 'cp -R /patch/. /work/ && ').$command,
        ];
    }

    /** Docker needs very little, and the secrets from .env must not reach it. */
    private static function environment(): array
    {
        $env = array_fill_keys(array_keys(getenv() + $_ENV), false);
        foreach (['PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'XDG_RUNTIME_DIR'] as $name) {
            $env[$name] = getenv($name, true);
        }

        return $env;
    }
}
