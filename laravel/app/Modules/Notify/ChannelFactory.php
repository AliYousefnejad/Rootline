<?php

namespace App\Modules\Notify;

use SensitiveParameter;

/** Checks the settings of one configured channel and creates it. Sends no request. */
final class ChannelFactory
{
    private const string TELEGRAM_API = 'https://api.telegram.org';

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws NotifyException naming the channel and the setting, never the value
     */
    public static function make(#[SensitiveParameter] array $config): Channel
    {
        $name = $config['name'] ?? null;
        if (! is_string($name) || trim($name) === '') {
            throw NotifyException::permanent('a channel has an empty name');
        }
        $setting = fn (string $key): string => self::required($name, $key, $config[$key] ?? null);

        return match ($config['type'] ?? null) {
            'telegram' => new Telegram(
                $name,
                $setting('bot_token'),
                $setting('chat_id'),
                isset($config['api_url']) ? $setting('api_url') : self::TELEGRAM_API,
            ),
            'slack' => new Slack(new Endpoint($name, 'webhook_url', $setting('webhook_url'))),
            'webhook' => new Webhook(new Endpoint($name, 'url', $setting('url'))),
            default => throw self::invalid($name, 'type', 'is unknown; use telegram, slack or webhook'),
        };
    }

    public static function invalid(string $channel, string $setting, string $problem): NotifyException
    {
        return NotifyException::permanent("channel `{$channel}`: {$setting} {$problem}");
    }

    private static function required(string $channel, string $setting, #[SensitiveParameter] mixed $value): string
    {
        // Chat ids are usually numbers, and config files often leave them unquoted.
        if ($setting === 'chat_id' && is_int($value)) {
            $value = (string) $value;
        }
        if ($value !== null && ! is_string($value)) {
            throw self::invalid($channel, $setting, 'has the wrong type');
        }
        $value = trim($value ?? '');

        return $value !== '' ? $value : throw self::invalid($channel, $setting, 'is empty');
    }
}
