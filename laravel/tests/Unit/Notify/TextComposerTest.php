<?php

namespace Tests\Unit\Notify;

use App\Modules\Notify\Message;
use App\Modules\Notify\TextComposer;
use Tests\TestCase;

class TextComposerTest extends TestCase
{
    private const LINK = 'https://rootline.test/i/1';

    /** @param array<string, ?string> $changes */
    private function compose(array $changes = [], int $limit = 4096): string
    {
        return TextComposer::compose(new Message(...[
            'reason' => 'new',
            'project' => 'shop',
            'environment' => 'production',
            'title' => 'TypeError: x is undefined',
            'location' => 'src/cart.ts:42',
            'commit' => '0123456789abcdef',
            'url' => self::LINK,
            ...$changes,
        ]), $limit);
    }

    private function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    public function test_full_message(): void
    {
        $this->assertSame(
            "New error in shop (production)\nTypeError: x is undefined\nsrc/cart.ts:42\nCommit 0123456789\n".self::LINK,
            $this->compose(),
        );
    }

    public function test_headline_follows_the_reason(): void
    {
        $this->assertStringStartsWith("Regression in shop (production)\n", $this->compose(['reason' => 'regression']));
        $this->assertStringStartsWith("Error update in shop (production)\n", $this->compose(['reason' => 'spike']));
    }

    public function test_missing_details_leave_no_empty_lines(): void
    {
        $text = $this->compose(['environment' => '', 'location' => null, 'commit' => ' ', 'title' => "a\n\nb"]);

        $this->assertSame("New error in shop\na b\n".self::LINK, $text);
    }

    public function test_untrusted_text_cannot_add_lines(): void
    {
        $text = $this->compose(['title' => "a\u{2028}b\u{A0}c", 'location' => "x\r\ny", 'commit' => "ab\ncd"]);

        $this->assertSame("New error in shop (production)\na b c\nx y\nCommit ab cd\n".self::LINK, $text);
    }

    public function test_emoji_title_is_cut_and_link_survives(): void
    {
        foreach (['', 'x'] as $padding) {
            $text = $this->compose([
                'title' => $padding.str_repeat('🔥', 5000),
                'location' => str_repeat('é/', 5000),
                'project' => str_repeat('p', 5000),
            ]);

            $this->assertContains($this->units($text), [4095, 4096]);
            $this->assertStringEndsWith("\n".self::LINK, $text);
            $this->assertStringContainsString("🔥…\n", $text);
        }
    }

    public function test_link_survives_a_limit_that_is_too_small(): void
    {
        $this->assertStringEndsWith("\n".self::LINK, $this->compose(limit: 10));
    }

    public function test_truncate_edges(): void
    {
        $this->assertSame('abc', TextComposer::truncate('abc', 3));
        $this->assertSame('ab…', TextComposer::truncate('abcd', 3));
        $this->assertSame('🔥…', TextComposer::truncate('🔥🔥', 3));
        $this->assertSame('…', TextComposer::truncate('🔥🔥', 2));
        $this->assertSame('', TextComposer::truncate('abc', 0));
    }

    public function test_invalid_utf8_is_replaced(): void
    {
        $this->assertStringContainsString("\nbad ? byte\n", $this->compose(['title' => "bad \xFF byte"]));
    }
}
