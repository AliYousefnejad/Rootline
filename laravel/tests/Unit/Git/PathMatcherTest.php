<?php

namespace Tests\Unit\Git;

use App\Modules\Git\PathMatcher;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class PathMatcherTest extends TestCase
{
    private const array FILES = [
        'app/Foo.php',
        'legacy/app/Foo.php',
        'index.php',
        'admin/index.php',
        'src/a/util.js',
        'src/b/util.js',
        'lib/only.rb',
    ];

    #[TestWith(['/var/www/html/releases/2026/app/Foo.php', 'app/Foo.php'])]
    #[TestWith(['/srv/legacy/app/Foo.php', 'legacy/app/Foo.php'])]
    #[TestWith(['C:\\sites\\shop\\app\\Foo.php', 'app/Foo.php'])]
    #[TestWith(['webpack:///./src/a/util.js', 'src/a/util.js'])]
    #[TestWith(['../../src/b/util.js', 'src/b/util.js'])]
    #[TestWith(['app:///other/only.rb', 'lib/only.rb'])]
    #[TestWith(['index.php', 'index.php'])]
    // Only the file name matches and it is not unique.
    #[TestWith(['/var/www/index.php', null])]
    #[TestWith(['/x/util.js', null])]
    #[TestWith(['/x/missing.js', null])]
    #[TestWith(['Foo.php/', null])]
    #[TestWith(['', null])]
    #[TestWith(['/', null])]
    public function test_matches(string $reported, ?string $expected): void
    {
        foreach ([self::FILES, array_reverse(self::FILES)] as $files) {
            $matcher = new PathMatcher($reported);
            array_walk($files, fn (string $file) => $matcher->add($file));
            $this->assertSame($expected, $matcher->result());
        }
    }
}
