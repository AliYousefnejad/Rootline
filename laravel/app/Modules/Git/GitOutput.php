<?php

namespace App\Modules\Git;

/** Result of a finished git command. */
final readonly class GitOutput
{
    public function __construct(
        /** Null if a signal stopped git. */
        public ?int $code,
        public string $stdout,
        /** The output was longer than the limit and was cut off. */
        public bool $truncated,
        private string $stderr,
    ) {}

    public function toException(): GitException
    {
        return new GitException('git failed: '.match (true) {
            $this->stderr !== '' => $this->stderr,
            $this->code !== null => "exit code {$this->code}",
            default => 'stopped by a signal',
        });
    }
}
