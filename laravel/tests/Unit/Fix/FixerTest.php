<?php

namespace Tests\Unit\Fix;

use App\Modules\Fix\Attempt;
use App\Modules\Fix\Bug;
use App\Modules\Fix\Fixer;
use App\Modules\Fix\Limits;
use App\Modules\Fix\Workspace;
use App\Modules\Git\Mirrors;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\LocalSandbox;
use Tests\ScriptedModel;
use Tests\Shop;

/** What an AI can and cannot do, played with fixed scripts. */
class FixerTest extends TestCase
{
    private const array DONE = ['done', ['cause' => 'count may be missing', 'summary' => 'counts one']];

    private const array NEW_TEST = ['write_file', ['path' => 'tests/MissingCountTest.php', 'content' => Shop::NEW_TEST]];

    private const array FIX = ['write_file', ['path' => 'app/total.php', 'content' => Shop::FIXED]];

    private Shop $shop;

    private string $root;

    private ScriptedModel $model;

    protected function setUp(): void
    {
        $this->shop = new Shop;
        $this->root = sys_get_temp_dir().'/rootline-git-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->root]))->run();
    }

    private function play(array $script, Limits $limits = new Limits): Attempt
    {
        $mirrors = new Mirrors($this->root, allowLocal: true);
        $mirrors->sync('shop', $this->shop->path);
        $snapshot = $mirrors->snapshot('shop', $this->shop->sha);
        $workspace = new Workspace($snapshot, new LocalSandbox, null, '$PHP run.php');
        $this->assertTrue($workspace->test()->passed(), $workspace->test()->output);
        $this->model = new ScriptedModel($script);

        return (new Fixer($this->model, $snapshot, $workspace, $limits))->fix(new Bug('E: x', 'app/total.php:7', ''));
    }

    public function test_accepts_a_proven_fix(): void
    {
        $attempt = $this->play([
            ['read_file', ['path' => 'app/total.php', 'first' => 5, 'last' => 8]],
            ['search', ['text' => 'total(', 'prefix' => '']],
            self::NEW_TEST,
            ['run_tests', []],
            ['replace', ['path' => 'app/total.php', 'old' => "\$item['count']", 'new' => "(\$item['count'] ?? 1)"]],
            ['run_tests', []],
            self::DONE,
        ]);

        $this->assertTrue($attempt->proven);
        $this->assertSame(['tests/MissingCountTest.php' => Shop::NEW_TEST, 'app/total.php' => Shop::FIXED], $attempt->changes);
        $this->assertSame([700, 70], [$attempt->inputTokens, $attempt->outputTokens]);
        $this->assertStringContainsString("7\t        \$sum +=", $this->model->heard[1]);
        $this->assertStringContainsString('tests/TotalTest.php:4', $this->model->heard[2]);
        $this->assertStringContainsString('Undefined array key', $this->model->heard[4]);
        $this->assertStringContainsString('All tests passed', $this->model->heard[6]);
    }

    public function test_rejects_what_proves_nothing(): void
    {
        $always = ['write_file', ['path' => 'tests/MissingCountTest.php', 'content' => "<?php\ncheck(true);\n"]];
        foreach ([
            'no new or changed test' => [self::FIX],
            'Only tests were changed' => [self::NEW_TEST],
            'does not fail without the fix' => [$always, self::FIX],
            'do not pass with the fix' => [self::NEW_TEST, ['write_file', ['path' => 'app/other.php', 'content' => 'x']]],
        ] as $reason => $script) {
            $attempt = $this->play([...$script, self::DONE]);
            $this->assertFalse($attempt->proven, $reason);
            $this->assertSame([], $attempt->changes);
            $this->assertStringContainsString($reason, end($this->model->heard));
        }
    }

    public function test_rejects_a_fix_that_weakens_existing_tests(): void
    {
        $attempt = $this->play([
            ['write_file', ['path' => 'app/total.php', 'content' => "<?php\nfunction total(array \$items): int\n{\n    return 5;\n}\n"]],
            ['write_file', ['path' => 'tests/TotalTest.php', 'content' => Shop::NEW_TEST]],
            self::DONE,
        ]);

        $this->assertFalse($attempt->proven);
        $this->assertStringContainsString('existing tests, unchanged, do not pass', end($this->model->heard));
    }

    public function test_protects_files_and_secrets(): void
    {
        $write = fn (string $path) => ['write_file', ['path' => $path, 'content' => 'x']];
        $this->play([
            $write('.github/workflows/ci.yml'), $write('.gitlab-ci.yml'), $write('.env'), $write('a/.git/config'),
            $write('../outside'), $write('/etc/x'), $write('link/x'), $write('link'), $write('app/total.php/x'), $write('vendor/x.php'),
            ['read_file', ['path' => '.env', 'first' => 1, 'last' => 9]],
            ['read_file', ['path' => 'link/passwd', 'first' => 1, 'last' => 9]],
            ['search', ['text' => 'very-secret', 'prefix' => '']],
            ['search', ['text' => '--open-files-in-pager=id', 'prefix' => '']],
            ['delete_everything', []],
            ['read_file', ['path' => 'app/total.php']],
        ]);

        $heard = array_slice($this->model->heard, 1);
        foreach (range(0, 9) as $i) {
            $this->assertStringContainsString('must not be changed', $heard[$i], (string) $i);
        }
        $this->assertStringContainsString('must not be read', $heard[10]);
        $this->assertStringContainsString('must not be read', $heard[11]);
        $this->assertSame(['Nothing found.', 'Nothing found.', 'There is no such tool.'], array_slice($heard, 12, 3));
        $this->assertStringContainsString('not complete', $heard[15]);
    }

    public function test_stops_at_the_limits(): void
    {
        $list = array_fill(0, 50, ['list_files', ['prefix' => '']]);
        $this->assertStringContainsString('limit', $this->play($list, new Limits(steps: 3))->summary);
        $this->assertCount(3, $this->model->heard);
        $this->play($list, new Limits(tokens: 200));
        $this->assertCount(2, $this->model->heard);
    }

    public function test_leaves_nothing_behind(): void
    {
        $before = glob(sys_get_temp_dir().'/rootline-{fix,index}-*', GLOB_BRACE);
        $this->play([self::NEW_TEST, self::FIX, self::DONE]);
        gc_collect_cycles();
        $this->assertSame($before, glob(sys_get_temp_dir().'/rootline-{fix,index}-*', GLOB_BRACE));
        $this->assertSame('main', $this->shop->git($this->shop->path, 'branch', '--format=%(refname:short)'));
    }
}
