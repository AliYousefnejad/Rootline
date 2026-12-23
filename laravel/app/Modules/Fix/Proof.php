<?php

namespace App\Modules\Fix;

/** Three runs that show a fix is real. The AI's own word does not count. */
final readonly class Proof
{
    private function __construct(public ?string $problem) {}

    public static function of(Patch $patch, Workspace $workspace): self
    {
        return new self(match (true) {
            $patch->tests() === [] => 'There is no new or changed test that shows the bug.',
            $patch->code() === [] => 'Only tests were changed, not the code.',
            ! $workspace->test($patch->tests())->failed() => 'The new test does not fail without the fix, so it does not show the bug.',
            ! ($all = $workspace->test($patch->changes()))->passed() => "The tests do not pass with the fix:\n".$all->output,
            // Otherwise a fix could pass by weakening the tests that were there before.
            ! ($old = $workspace->test($patch->code()))->passed() => "The existing tests, unchanged, do not pass with the fix:\n".$old->output,
            default => null,
        });
    }
}
