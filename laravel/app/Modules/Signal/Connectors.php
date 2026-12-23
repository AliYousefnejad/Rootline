<?php

namespace App\Modules\Signal;

final class Connectors
{
    public static function find(string $name): ?Connector
    {
        return match ($name) {
            'sentry' => new Sentry,
            default => null,
        };
    }
}
