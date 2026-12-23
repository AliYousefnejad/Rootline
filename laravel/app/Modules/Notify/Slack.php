<?php

namespace App\Modules\Notify;

/** Slack incoming webhooks: https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks. */
final readonly class Slack implements Channel
{
    /**
     * Slack cuts at 40,000 characters. Escaping can make the text five times
     * longer, so this stays well below that.
     */
    private const int MAX_TEXT = 4000;

    public function __construct(private Endpoint $endpoint) {}

    public function send(Message $message): void
    {
        $text = TextComposer::compose($message, self::MAX_TEXT);
        // Without escaping, `<!channel>` in an error title would notify everyone.
        $text = strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);

        $this->endpoint->check($this->endpoint->post(['text' => $text]));
    }
}
