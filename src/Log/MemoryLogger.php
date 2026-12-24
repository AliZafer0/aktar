<?php

declare(strict_types=1);

namespace Aktar\Log;

/** Olayları bellekte tutar: testler ve istek sonunda toplu işlem için. */
final class MemoryLogger implements Logger
{
    /** @var list<Event> */
    public array $events = [];

    public function log(Event $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<Event> */
    public function named(string $name): array
    {
        return array_values(array_filter($this->events, static fn (Event $e): bool => $e->name === $name));
    }
}
