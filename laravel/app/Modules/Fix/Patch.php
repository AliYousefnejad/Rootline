<?php

namespace App\Modules\Fix;

use App\Modules\Git\Snapshot;

/** The changes of the AI. They live in memory only, on top of a commit. */
final class Patch
{
    private const int MAX_FILES = 10;

    private const int MAX_SIZE = 200_000;

    /** These decide what runs on other machines, or hold secrets. */
    private const string PROTECTED = '~(^|/)(\.git[^/]*|\.circleci|\.husky|\.env[^/]*|Jenkinsfile|Dockerfile|Makefile|docker-compose[^/]*|compose\.ya?ml|azure-pipelines[^/]*|bitbucket-pipelines[^/]*|vendor|node_modules)(/|$)~i';

    private const string SECRET = '~(^|/)(\.env[^/]*|auth\.json|\.npmrc|\.netrc|id_[a-z0-9]+|[^/]*\.(pem|key|p12|pfx|keystore|jks))$~i';

    private const string TEST = '~(^|/)(tests?|specs?|__tests__)/|(Test|_test|_spec|\.test|\.spec)\.[a-z]+$|(^|/)test_[^/]+\.py$~';

    /** @var array<string, string> */
    private array $changes = [];

    public function __construct(private readonly Snapshot $snapshot) {}

    /** @return list<string> */
    public function files(): array
    {
        return array_values(array_unique([...$this->snapshot->files(), ...array_keys($this->changes)]));
    }

    public function read(string $path): ?string
    {
        // `.env.example` holds no secrets and is useful to read.
        if (preg_match(self::SECRET, $path) && ! str_ends_with($path, '.example')) {
            return null;
        }

        return $this->changes[$path] ?? $this->snapshot->read($path);
    }

    /** @return ?string What is wrong, or null when it was saved. */
    public function write(string $path, string $content): ?string
    {
        if (preg_match(self::PROTECTED, $path) || ! $this->snapshot->isWritable($path)) {
            return 'This path must not be changed.';
        }
        if (! isset($this->changes[$path]) && count($this->changes) >= self::MAX_FILES) {
            return 'Too many changed files. Make a smaller fix.';
        }
        if (strlen($content) > self::MAX_SIZE || str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8')) {
            return 'The content is too large or not text.';
        }
        foreach (array_keys($this->changes) as $other) {
            if (str_starts_with($path, "{$other}/") || str_starts_with($other, "{$path}/")) {
                return 'A file cannot also be a folder.';
            }
        }
        if ($content === $this->snapshot->read($path)) {
            unset($this->changes[$path]);
        } else {
            $this->changes[$path] = $content;
        }

        return null;
    }

    /** @return array<string, string> */
    public function changes(): array
    {
        return $this->changes;
    }

    /** @return array<string, string> */
    public function tests(): array
    {
        return array_filter($this->changes, fn ($path) => preg_match(self::TEST, $path) === 1, ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, string> */
    public function code(): array
    {
        return array_diff_key($this->changes, $this->tests());
    }
}
