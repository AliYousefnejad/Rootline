<?php

namespace App\Modules\Notify;

/** Posts the message as JSON to any URL. */
final readonly class Webhook implements Channel
{
    public function __construct(private Endpoint $endpoint) {}

    public function send(Message $message): void
    {
        $this->endpoint->check($this->endpoint->post([
            'reason' => $message->reason,
            'project' => $message->project,
            'environment' => $message->environment,
            'title' => $message->title,
            'location' => $message->location,
            'commit' => $message->commit,
            'url' => $message->url,
        ]));
    }
}
