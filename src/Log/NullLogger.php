<?php

declare(strict_types=1);

namespace Aktar\Log;

/** Hiçbir şey yazmaz. Hattın öntanımlı kaydı. */
final class NullLogger implements Logger
{
    public function log(Event $event): void
    {
    }
}
