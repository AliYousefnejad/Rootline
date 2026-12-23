<?php

namespace Tests\Unit\Git;

use App\Modules\Git\Text;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class TextTest extends TestCase
{
    private const string DATA = "one\r\ntwo\nthree\nfour\n";

    #[TestWith([false, 1, 1, [1, 2]])]
    #[TestWith([false, 4, 1, [3, 4]])]
    #[TestWith([false, 2, PHP_INT_MAX, [1, 2, 3, 4]])]
    #[TestWith([false, 2, -1, [2]])]
    #[TestWith([true, 3, 0, [3]])]
    #[TestWith([false, 0, 2, []])]
    #[TestWith([false, 5, 2, []])]
    #[TestWith([false, PHP_INT_MAX, 2, []])]
    public function test_cuts_lines(bool $truncated, int $line, int $context, array $numbers): void
    {
        $this->assertSame($numbers, array_column(Text::lines(self::DATA, $truncated, $line, $context), 'number'));
    }

    public function test_line_text(): void
    {
        $text = fn (string $data, int $line = 1) => array_column(Text::lines($data, false, $line, 0), 'text');
        $this->assertSame(['one'], $text(self::DATA));
        $this->assertSame(['four'], $text(self::DATA, 4));
        $this->assertSame(['b'], $text("a\nb", 2));
        $this->assertSame([''], $text("\n"));
        $this->assertSame([], $text("\n", 2));
        $this->assertSame([], $text(''));
        $this->assertSame([], $text("a\0b\n"));
        $this->assertSame(["caf\u{fffd}"], $text("caf\xe9"));
        $this->assertSame([str_repeat('é', 500)], $text(str_repeat('é', 900)));
        $this->assertSame([], Text::lines('half a li', true, 1, 0));
    }
}
