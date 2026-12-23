<?php

namespace Tests\Unit\Git;

use App\Modules\Git\GitException;
use App\Modules\Git\Validate;
use PHPUnit\Framework\TestCase;

class ValidateTest extends TestCase
{
    public function test_keys(): void
    {
        $this->check('key', ['a', 'shop_api-2'], ['', 'A', 'a/b', '..', 'a.b', 'a b', "a\n", 'é', str_repeat('a', 101)]);
    }

    public function test_revs(): void
    {
        $this->check(
            'rev',
            ['main', 'v1.2.3', 'feature/x', 'pkg@1.0.0+build', 'app-abcdef1', str_repeat('a', 250)],
            [
                '', '-x', '--all', 'a..b', 'a@{1}', 'a:b', 'a^', 'a~1', 'a b', "a\0b", "a\nb", "main\n", '*',
                str_repeat('a', 251),
            ],
        );
    }

    public function test_shas(): void
    {
        $sha = str_repeat('a', 40);
        $this->check(
            'fullSha',
            [$sha, str_repeat('a', 64)],
            ['', 'abcdef1', 'HEAD', str_repeat('g', 40), "{$sha}a", "{$sha}\n"],
        );
    }

    public function test_paths(): void
    {
        $this->check(
            'path',
            ['a.rs', 'src/a b.rs', 'app/[id]/page.tsx', 'ü/*.txt', '0'],
            ['', '/etc/passwd', '../a', 'a/../b', 'a//b', 'a/', './a', '-a', "a\0", ':(glob)x', "caf\xe9"],
        );
    }

    private function check(string $rule, array $valid, array $invalid): void
    {
        foreach ($valid as $value) {
            Validate::$rule($value);
        }
        foreach ($invalid as $value) {
            try {
                Validate::$rule($value);
            } catch (GitException $e) {
                $this->assertStringStartsWith('invalid input: ', $e->getMessage());

                continue;
            }
            $this->fail("{$rule} accepts ".json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }
}
