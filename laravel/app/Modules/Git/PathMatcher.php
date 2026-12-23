<?php

namespace App\Modules\Git;

/** Finds the tracked file that best matches a path from a stack trace. */
final class PathMatcher
{
    private readonly string $exact;

    /** @var list<string> Parts of the reported path, last part first. */
    private readonly array $wanted;

    /** @var array{int, bool} Number of matching parts, and whether the whole tracked path matched. */
    private array $best = [0, false];

    private ?string $found = null;

    public function __construct(string $reported)
    {
        $reported = str_replace('\\', '/', $reported);
        // Drops schemes such as `file://`, `app:///` and `webpack:///`.
        $reported = explode('://', $reported, 2)[1] ?? $reported;
        $wanted = [];
        foreach (array_reverse(explode('/', $reported)) as $part) {
            // What comes before `..` is unknown, so only the part after it counts.
            if ($part === '..') {
                break;
            }
            if ($part !== '' && $part !== '.') {
                $wanted[] = $part;
            }
        }
        $this->exact = implode('/', array_reverse($wanted));
        $this->wanted = array_slice($wanted, 0, 256);
    }

    public function add(string $file): void
    {
        if ($this->wanted === [] || $this->found === $this->exact) {
            return;
        }
        if ($file === $this->exact) {
            $this->found = $file;

            return;
        }
        // Skips most files without splitting them.
        if (! str_ends_with($file, $this->wanted[0])) {
            return;
        }
        $tracked = array_reverse(explode('/', $file));
        $parts = 0;
        while (isset($tracked[$parts], $this->wanted[$parts]) && $tracked[$parts] === $this->wanted[$parts]) {
            $parts++;
        }
        // A tracked path that is fully inside the reported one beats a partial match of
        // the same length. A bare file name is too weak for that and must be unique.
        $score = [$parts, $parts > 1 && $parts === count($tracked)];
        if ($parts > 0 && $score > $this->best) {
            $this->best = $score;
            $this->found = $file;
        } elseif ($score === $this->best) {
            $this->found = null;
        }
    }

    /** Null if nothing matches or the match is ambiguous. */
    public function result(): ?string
    {
        return $this->found;
    }
}
