<?php

declare(strict_types=1);

namespace Aktar\Sanitize;

/** HTML belgesi temizlenemedi. `kind`: unreadable, too_large, too_complex, too_deep. */
final class HtmlException extends \RuntimeException
{
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
