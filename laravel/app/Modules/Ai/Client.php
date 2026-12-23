<?php

namespace App\Modules\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SensitiveParameter;

/** HTTP for both providers: waiting, retries and errors without the key. */
final readonly class Client
{
    /** Models may think for minutes before they answer. */
    private const int TIMEOUT = 600;

    /** Seconds to wait before each new try. */
    private const array RETRIES = [5, 20, 60];

    public function __construct(private string $url, #[SensitiveParameter] public string $key) {}

    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'key' => '[redacted]'];
    }

    /** @return array<string, mixed> */
    public function post(string $path, #[SensitiveParameter] array $headers, array $body): array
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([...self::RETRIES, null] as $wait) {
            try {
                $reply = Http::withHeaders(array_filter($headers))->withoutRedirecting()
                    ->connectTimeout(10)->timeout(self::TIMEOUT)
                    ->withBody($json, 'application/json')->post(rtrim($this->url, '/').$path);
            } catch (ConnectionException) {
                $reply = null;
            }
            if ($reply?->successful()) {
                return is_array($reply->json()) ? $reply->json() : throw new AiException('the AI gave an unreadable answer');
            }
            $temporary = $reply === null || $reply->status() === 429 || $reply->status() >= 500;
            if (! $temporary || $wait === null) {
                break;
            }
            Sleep::for(min(120, max($wait, (int) $reply?->header('Retry-After'))))->seconds();
        }
        if ($reply === null) {
            throw new AiException('the AI did not answer');
        }
        $reason = $reply->json('error.message') ?? '';
        $reason = is_string($reason) && $this->key !== '' ? str_replace($this->key, '[redacted]', $reason) : '';

        throw new AiException("the AI answered {$reply->status()}: ".mb_substr($reason, 0, 300));
    }
}
