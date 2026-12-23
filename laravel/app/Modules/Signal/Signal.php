<?php

namespace App\Modules\Signal;

use Carbon\CarbonImmutable;

/** One error occurrence, independent of the tool that reported it. Already masked. */
final readonly class Signal
{
    /** @param list<Frame> $frames Most recent call first. */
    public function __construct(
        /** Unique per source, so a repeated delivery is counted once. */
        public string $externalId,
        public string $environment,
        /** Whatever the tool calls the release. May or may not be a commit SHA. */
        public ?string $release,
        public string $exceptionType,
        public string $title,
        public array $frames,
        public CarbonImmutable $occurredAt,
        public ?string $url,
    ) {}

    /** The frame most likely to matter: the first application frame, else the first frame. */
    public function suspectFrame(): ?Frame
    {
        return array_find($this->frames, fn (Frame $frame) => $frame->inApp) ?? $this->frames[0] ?? null;
    }

    /** Same keys as the Rust version stores. */
    public function toArray(): array
    {
        return [
            'external_id' => $this->externalId,
            'environment' => $this->environment,
            'release' => $this->release,
            'exception_type' => $this->exceptionType,
            'title' => $this->title,
            'frames' => array_map(fn (Frame $f) => [
                'file' => $f->file, 'function' => $f->function, 'line' => $f->line, 'in_app' => $f->inApp,
            ], $this->frames),
            'occurred_at' => $this->occurredAt->toIso8601ZuluString('microsecond'),
            'url' => $this->url,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            externalId: $data['external_id'],
            environment: $data['environment'],
            release: $data['release'],
            exceptionType: $data['exception_type'],
            title: $data['title'],
            frames: array_map(
                fn (array $f) => new Frame($f['file'], $f['function'], $f['line'], $f['in_app']),
                $data['frames'],
            ),
            occurredAt: CarbonImmutable::parse($data['occurred_at']),
            url: $data['url'],
        );
    }
}
