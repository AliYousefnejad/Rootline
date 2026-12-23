<?php

namespace App\Modules\Git;

use Closure;
use OverflowException;
use SensitiveParameter;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** Runs the `git` binary with a fixed, minimal environment. */
final class GitCommand
{
    public const int NETWORK_TIMEOUT = 5 * 60;

    private const int LOCAL_TIMEOUT = 15;

    private const int OUTPUT_LIMIT = 5 * 1024 * 1024;

    private const int ERROR_LIMIT = 64 * 1024;

    private const int ERROR_CHARS = 500;

    /**
     * The only inherited variables. Everything else, such as `GIT_DIR`,
     * `GIT_TRACE_CURL` or the secrets from `.env`, could change what git does or leak.
     */
    private const array INHERITED = [
        'PATH', 'HOME', 'USER', 'LOGNAME', 'TMPDIR', 'LD_LIBRARY_PATH', 'SSH_AUTH_SOCK',
        'SSL_CERT_FILE', 'SSL_CERT_DIR', 'GIT_SSL_CAINFO', 'GIT_EXEC_PATH',
        'http_proxy', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY',
    ];

    /**
     * Git asks this helper for a login. The values stay in the environment, and
     * git only calls it for the origin it is configured for, also after a redirect.
     */
    private const string CREDENTIAL_HELPER = <<<'SH'
        !f() { test "$1" = get && printf 'username=%s\npassword=%s\n' "$ROOTLINE_GIT_USERNAME" "$ROOTLINE_GIT_TOKEN"; }; f
        SH;

    /** @var array<string, string> */
    private array $env = [
        'LC_ALL' => 'C',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_ATTR_NOSYSTEM' => '1',
        'GIT_TERMINAL_PROMPT' => '0',
        // Empty also turns off SSH_ASKPASS and core.askPass.
        'GIT_ASKPASS' => '',
        'GIT_SSH_COMMAND' => 'ssh -oBatchMode=yes -oConnectTimeout=20',
        'GIT_ALLOW_PROTOCOL' => '',
        'GIT_LITERAL_PATHSPECS' => '1',
        'GIT_NO_REPLACE_OBJECTS' => '1',
        'GIT_OPTIONAL_LOCKS' => '0',
    ];

    /** @var array<string, string> */
    private array $config = [
        'core.hooksPath' => '/dev/null',
        'http.followRedirects' => 'initial',
        'gc.autoDetach' => 'false',
        'maintenance.autoDetach' => 'false',
    ];

    private ?Credential $credential = null;

    private float $timeout = self::LOCAL_TIMEOUT;

    private ?string $input = null;

    /** A command that cannot use the network. */
    public function __construct(private readonly string $dir) {}

    /** A command on an existing mirror. */
    public static function inRepo(string $repo): self
    {
        $git = new self($repo);
        $git->env['GIT_DIR'] = $repo;

        return $git;
    }

    /** Allows one protocol, and one credential for one origin. */
    public function network(Access $access, #[SensitiveParameter] ?Credential $credential): self
    {
        $this->timeout = self::NETWORK_TIMEOUT;
        $this->env['GIT_ALLOW_PROTOCOL'] = $access->protocol;
        if ($access->httpOrigin !== null && $credential !== null) {
            foreach ([$credential->username, $credential->token] as $value) {
                // Not 0 is a match or invalid UTF-8.
                if ($value === '' || preg_match('/\p{Cc}/u', $value) !== 0) {
                    throw new GitException('invalid input: credential is empty or has control characters');
                }
            }
            $this->config["credential.{$access->httpOrigin}.helper"] = self::CREDENTIAL_HELPER;
            $this->credential = $credential;
        }

        return $this;
    }

    /** Text for the standard input of git. */
    public function input(string $input): self
    {
        $this->input = $input;

        return $this;
    }

    /** @param array<string, string> $env */
    public function with(array $env): self
    {
        $this->env = $env + $this->env;

        return $this;
    }

    public function timeout(float $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Runs to the end and returns the output for any exit code.
     *
     * @param  list<string>  $args
     * @param  ?Closure(string): void  $sink  Gets the output in parts instead of `GitOutput::$stdout`.
     */
    public function output(array $args, int $limit = self::OUTPUT_LIMIT, ?Closure $sink = null): GitOutput
    {
        $stdout = $stderr = '';
        $size = 0;
        $sink ??= function (string $data) use (&$stdout): void {
            $stdout .= $data;
        };
        $read = function (string $type, string $data) use (&$stderr, &$size, $limit, $sink): void {
            if ($type === Process::ERR) {
                // Keeps the start but reads to the end, so git never blocks.
                $stderr .= substr($data, 0, self::ERROR_LIMIT - strlen($stderr));
            } elseif ($size <= $limit) {
                $room = $limit - $size;
                $size += strlen($data);
                $sink(substr($data, 0, $room));
                if ($size > $limit) {
                    throw new OverflowException;
                }
            }
        };

        // The messages of process exceptions contain the command line, so they are not passed on.
        $code = $failure = null;
        try {
            $process = new Process(['git', ...$args], $this->dir, $this->environment(), $this->input, $this->timeout);
            $process->disableOutput();
            $code = $process->run($read);
        } catch (OverflowException) {
            $process->stop(0);
        } catch (ProcessSignaledException) {
            // Reported as a missing exit code.
        } catch (ProcessTimedOutException) {
            $failure = 'git timed out';
        } catch (ExceptionInterface) {
            $failure = 'git failed: could not run git';
        }
        if ($failure !== null) {
            throw new GitException($failure);
        }

        if ($this->credential !== null) {
            // Git does not print it, but a server message could echo it.
            $stderr = str_replace($this->credential->token, '[redacted]', $stderr);
        }

        return new GitOutput($code, $stdout, $size > $limit, Text::utf8(trim($stderr), self::ERROR_CHARS));
    }

    /**
     * Runs and returns the whole output. Fails on a non-zero exit code.
     *
     * @param  list<string>  $args
     * @param  ?Closure(string): void  $sink
     */
    public function success(array $args, int $limit = self::OUTPUT_LIMIT, ?Closure $sink = null): string
    {
        $output = $this->output($args, $limit, $sink);
        if ($output->truncated) {
            throw new GitException('git failed: output is too large');
        }
        if ($output->code !== 0) {
            throw $output->toException();
        }

        return $output->stdout;
    }

    /** @return array<string, string|false> */
    private function environment(): array
    {
        // Process adds everything from getenv() and $_ENV unless the name is set to false here.
        $env = array_fill_keys(array_keys(getenv() + $_ENV), false);
        foreach (self::INHERITED as $name) {
            // Local only: in PHP-FPM, getenv() would also return request parameters.
            $env[$name] = getenv($name, true);
        }
        if ($this->credential !== null) {
            $env['ROOTLINE_GIT_USERNAME'] = $this->credential->username;
            $env['ROOTLINE_GIT_TOKEN'] = $this->credential->token;
        }
        $env['GIT_CONFIG_COUNT'] = (string) count($this->config);
        foreach (array_keys($this->config) as $i => $key) {
            $env["GIT_CONFIG_KEY_{$i}"] = $key;
            $env["GIT_CONFIG_VALUE_{$i}"] = $this->config[$key];
        }

        return $this->env + $env;
    }
}
