<?php

namespace App\Modules\Notify;

use SensitiveParameter;

/** Telegram Bot API: https://core.telegram.org/bots/api#sendmessage. */
final readonly class Telegram implements Channel
{
    /** Telegram counts UTF-16 units. */
    private const int MAX_TEXT = 4096;

    private Endpoint $endpoint;

    /** @throws NotifyException */
    public function __construct(
        string $name,
        #[SensitiveParameter] string $token,
        private string $chatId,
        #[SensitiveParameter] string $apiUrl,
    ) {
        // The token becomes part of the URL path.
        if (preg_match('/^[A-Za-z0-9:_-]+$/D', $token) !== 1) {
            throw ChannelFactory::invalid($name, 'bot_token', 'contains invalid characters');
        }
        // The part after the bot id is the actual secret.
        $secrets = [$token, explode(':', $token, 2)[1] ?? ''];
        $this->endpoint = new Endpoint($name, 'api_url', rtrim($apiUrl, '/')."/bot{$token}/sendMessage", $secrets);
    }

    public function send(Message $message): void
    {
        // No `parse_mode`: the title is untrusted and must stay plain text.
        $response = $this->endpoint->post([
            'chat_id' => $this->chatId,
            'text' => TextComposer::compose($message, self::MAX_TEXT),
            'link_preview_options' => ['is_disabled' => true],
        ]);
        $status = $response->status();
        $wait = Endpoint::retryAfter($response);
        $reply = json_decode($response->body(), true);

        if (! is_array($reply) || ! is_bool($reply['ok'] ?? null)) {
            // Not from Telegram, for example an error page of a proxy.
            throw $response->successful()
                ? NotifyException::temporary('the reply is not a Telegram reply; check api_url', $wait)
                : $this->endpoint->failure($status, $wait, $response->body());
        }
        if ($reply['ok'] && $response->successful()) {
            return;
        }

        $code = $reply['error_code'] ?? null;
        $seconds = $reply['parameters']['retry_after'] ?? null;
        $description = $reply['description'] ?? null;
        throw $this->endpoint->failure(
            is_int($code) && $code >= 100 && $code <= 999 ? $code : $status,
            is_int($seconds) && $seconds >= 0 ? Endpoint::wait($seconds) : $wait,
            is_string($description) ? $description : '',
        );
    }
}
