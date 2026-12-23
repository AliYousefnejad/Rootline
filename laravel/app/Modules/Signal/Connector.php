<?php

namespace App\Modules\Signal;

use Symfony\Component\HttpFoundation\HeaderBag;

/** Implement this to support a new tool, then add it to Connectors. */
interface Connector
{
    /** Name used in the webhook URL and stored as the signal source. */
    public function name(): string;

    /** Whether $body (raw bytes) was signed with $secret. An empty secret is always rejected. */
    public function verify(HeaderBag $headers, string $body, string $secret): bool;

    /**
     * Null means a valid delivery that is not an error event and can be ignored.
     *
     * @throws InvalidPayload
     */
    public function parse(HeaderBag $headers, string $body): ?Signal;
}
