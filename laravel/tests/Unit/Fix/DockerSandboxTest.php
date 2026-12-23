<?php

namespace Tests\Unit\Fix;

use App\Modules\Fix\DockerSandbox;
use App\Modules\Fix\SandboxException;
use PHPUnit\Framework\TestCase;

/** With a stand-in for the docker command, which shows what the real one would get. */
class DockerSandboxTest extends TestCase
{
    private string $docker;

    protected function setUp(): void
    {
        $this->docker = tempnam(sys_get_temp_dir(), 'docker');
        chmod($this->docker, 0755);
    }

    protected function tearDown(): void
    {
        unlink($this->docker);
    }

    private function fake(string $script): DockerSandbox
    {
        file_put_contents($this->docker, "#!/bin/sh\n{$script}\n");

        return new DockerSandbox('php:8.5', 1, $this->docker);
    }

    public function test_is_locked_down(): void
    {
        $output = $this->fake('echo "$@"')->run('/tmp/x', 'make test', patch: '/tmp/p')->output;
        foreach (['--network none', '--cap-drop ALL', 'no-new-privileges', '--read-only', '--pids-limit', '--memory', 'readonly', '--rm'] as $part) {
            $this->assertStringContainsString($part, $output);
        }
        $this->assertStringEndsWith("php:8.5 -c cp -R /patch/. /work/ && make test\n", $output);
        $this->assertStringNotContainsString('--network none', $this->fake('echo "$@"')->run('/tmp/x', 'y', network: true)->output);
    }

    public function test_secrets_do_not_reach_it(): void
    {
        $_ENV['ROOTLINE_SECRET_X'] = 'hidden-1';
        putenv('AI_KEY=hidden-2');
        $output = $this->fake('env')->run('/tmp/x', 'y')->output;
        unset($_ENV['ROOTLINE_SECRET_X']);
        putenv('AI_KEY');
        $this->assertStringContainsString('PATH=', $output);
        $this->assertStringNotContainsString('hidden', $output);
    }

    public function test_reports_how_it_ended(): void
    {
        $this->assertTrue($this->fake('exit 0')->run('/tmp/x', 'y')->passed());
        $this->assertTrue($this->fake('exit 1')->run('/tmp/x', 'y')->failed());
        $slow = $this->fake('[ "$1" = kill ] || exec sleep 5')->run('/tmp/x', 'y');
        $this->assertFalse($slow->passed() || $slow->failed(), 'a timeout proves nothing');

        $this->expectException(SandboxException::class);
        $this->fake('echo "docker: permission denied" >&2; exit 126')->run('/tmp/x', 'y');
    }
}
