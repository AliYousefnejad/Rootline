<?php

namespace Tests\Unit\Git;

use App\Modules\Git\Access;
use App\Modules\Git\Credential;
use App\Modules\Git\GitCommand;
use App\Modules\Git\GitException;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/** Runs a script named `git` that is placed first in PATH. */
class GitCommandTest extends TestCase
{
    private const array SECRETS = [
        'APP_KEY', 'DB_PASSWORD', 'GIT_DIR', 'GIT_TRACE_CURL', 'GIT_SSH', 'SSH_ASKPASS', 'SYMFONY_DOTENV_VARS',
    ];

    private string $dir;

    private string $path;

    private array $env;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/rootline-git-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->path = getenv('PATH');
        $this->env = $_ENV;
        putenv("PATH={$this->dir}:{$this->path}");
    }

    protected function tearDown(): void
    {
        putenv("PATH={$this->path}");
        $_ENV = $this->env;
        foreach (self::SECRETS as $name) {
            putenv($name);
            unset($_SERVER[$name]);
        }
        (new Filesystem)->deleteDirectory($this->dir);
    }

    private function git(string $script): GitCommand
    {
        file_put_contents("{$this->dir}/git", "#!/bin/sh\n{$script}\n");
        chmod("{$this->dir}/git", 0755);

        return new GitCommand($this->dir);
    }

    public function test_environment_has_only_known_variables(): void
    {
        // The same three places Laravel loads `.env` into.
        foreach (self::SECRETS as $name) {
            putenv("{$name}=leaked");
            $_ENV[$name] = $_SERVER[$name] = 'leaked';
        }
        $env = $this->git('exec env')->success([]);

        $this->assertStringNotContainsString('leaked', $env);
        preg_match_all('/^(\w+)=/m', $env, $names);
        $this->assertSame([], array_values(array_diff($names[1], [
            'PATH', 'HOME', 'USER', 'LOGNAME', 'TMPDIR', 'LD_LIBRARY_PATH', 'SSH_AUTH_SOCK', 'SSL_CERT_FILE',
            'SSL_CERT_DIR', 'GIT_SSL_CAINFO', 'GIT_EXEC_PATH', 'http_proxy', 'https_proxy', 'HTTPS_PROXY',
            'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY', 'LC_ALL', 'GIT_CONFIG_NOSYSTEM', 'GIT_CONFIG_GLOBAL',
            'GIT_ATTR_NOSYSTEM', 'GIT_TERMINAL_PROMPT', 'GIT_ASKPASS', 'GIT_SSH_COMMAND', 'GIT_ALLOW_PROTOCOL',
            'GIT_LITERAL_PATHSPECS', 'GIT_NO_REPLACE_OBJECTS', 'GIT_OPTIONAL_LOCKS', 'GIT_CONFIG_COUNT',
            'GIT_CONFIG_KEY_0', 'GIT_CONFIG_KEY_1', 'GIT_CONFIG_KEY_2', 'GIT_CONFIG_KEY_3',
            'GIT_CONFIG_VALUE_0', 'GIT_CONFIG_VALUE_1', 'GIT_CONFIG_VALUE_2', 'GIT_CONFIG_VALUE_3',
            'PWD', 'OLDPWD', 'SHLVL', '_', // Set by sh itself.
        ])));
        $this->assertStringContainsString("\nGIT_ASKPASS=\n", "\n{$env}");
        $this->assertStringContainsString("\nGIT_ALLOW_PROTOCOL=\n", "\n{$env}");
    }

    public function test_credential_only_goes_to_http_remotes(): void
    {
        $credential = new Credential('reader', 's3cr3t');
        $env = fn (Access $access) => $this->git('echo "$@"; exec env')->network($access, $credential)->success(['fetch']);

        $https = $env(new Access('https', 'https://example.com'));
        $this->assertStringStartsWith("fetch\n", $https);
        $this->assertStringContainsString('GIT_CONFIG_KEY_4=credential.https://example.com.helper', $https);
        $this->assertSame(1, substr_count($https, 's3cr3t'));
        $this->assertStringNotContainsString('s3cr3t', $env(new Access('ssh')));
    }

    public function test_output_limit(): void
    {
        $output = $this->git('exec yes')->output([], 100_001);
        $this->assertTrue($output->truncated);
        $this->assertSame(100_001, strlen($output->stdout));

        $exact = $this->git('printf 12345')->output([], 5);
        $this->assertSame(['12345', false], [$exact->stdout, $exact->truncated]);

        $this->expectExceptionMessage('git failed: output is too large');
        $this->git('exec yes')->success([]);
    }

    public function test_timeout_does_not_show_the_command(): void
    {
        $this->expectExceptionObject(new GitException('git timed out'));
        $this->git('exec sleep 20')->timeout(0.2)->success(['secret-argument']);
    }

    public function test_long_errors_are_cut(): void
    {
        $output = $this->git('yes é | head -c 3000000 >&2; exit 3')->output([]);
        $this->assertSame(3, $output->code);
        $this->assertSame(strlen('git failed: ') + 500, mb_strlen($output->toException()->getMessage()));
    }

    public function test_exit_without_message(): void
    {
        $this->assertSame('git failed: exit code 4', $this->git('exit 4')->output([])->toException()->getMessage());
        $this->assertSame(
            'git failed: stopped by a signal',
            $this->git('kill -9 $$')->output([])->toException()->getMessage(),
        );
    }

    public function test_token_is_removed_from_errors(): void
    {
        $git = $this->git('echo "denied: $ROOTLINE_GIT_TOKEN" >&2; exit 1')
            ->network(new Access('https', 'https://example.com'), new Credential('reader', 's3cr3t '));
        try {
            $git->success([]);
            $this->fail('no error');
        } catch (GitException $e) {
            $this->assertSame('git failed: denied: [redacted]', $e->getMessage());
        }
        ob_start();
        var_dump($git, $e);
        $this->assertStringNotContainsString('s3cr3t', ob_get_clean().$e);
    }
}
