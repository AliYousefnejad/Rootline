<?php

namespace App\Modules\Ai;

final class ModelFactory
{
    /** @param array{provider: ?string, url: ?string, model: ?string, key: ?string} $config */
    public static function make(array $config): Model
    {
        if (blank($config['model'])) {
            throw new AiException('AI_MODEL is not set');
        }
        [$model, $key, $url] = [$config['model'], (string) $config['key'], $config['url']];

        return match ($config['provider']) {
            'openai' => new OpenAiModel(new Client($url ?: 'https://api.openai.com/v1', $key), $model),
            'anthropic' => new AnthropicModel(new Client($url ?: 'https://api.anthropic.com/v1', $key), $model),
            default => throw new AiException('AI_PROVIDER must be openai or anthropic'),
        };
    }
}
