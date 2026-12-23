<?php

namespace App\Modules\Git;

use SensitiveParameter;

/** Read-only HTTPS credential. SSH uses the keys of the user running Rootline. */
final readonly class Credential
{
    public function __construct(
        public string $username,
        #[SensitiveParameter] public string $token,
    ) {}

    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'token' => '[redacted]'];
    }
}
