<?php

namespace App\Modules\Notify;

/** Implement this to support a new channel type, then add it to ChannelFactory. */
interface Channel
{
    /** @throws NotifyException */
    public function send(Message $message): void;
}
