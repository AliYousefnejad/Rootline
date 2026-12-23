<?php

namespace App\Modules\Ai;

/** Something the model may ask for. */
final readonly class Tool
{
    /** @param array<string, array<string, mixed>> $properties JSON Schema by parameter name. All are required. */
    public function __construct(public string $name, public string $description, public array $properties = []) {}

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => (object) $this->properties,
            'required' => array_keys($this->properties),
            'additionalProperties' => false,
        ];
    }
}
