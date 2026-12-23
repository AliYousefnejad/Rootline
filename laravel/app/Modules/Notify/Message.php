<?php

namespace App\Modules\Notify;

final readonly class Message
{
    public function __construct(
        /** `new`, `regression` or `fix`. */
        public string $reason,
        public string $project,
        public string $environment,
        public string $title,
        public ?string $location,
        public ?string $commit,
        public string $url,
    ) {}
}
