<?php

namespace App\Modules\Ai;

/** One AI provider. Implement this to support another API, then add it to ModelFactory. */
interface Model
{
    /**
     * @param  list<Tool>  $tools
     * @param  list<string|Reply|array<string, string>>  $history  A text from us, a reply of the
     *                                                             model, or tool results by call id.
     *
     * @throws AiException
     */
    public function reply(string $instructions, array $tools, array $history): Reply;
}
