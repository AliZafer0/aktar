<?php

declare(strict_types=1);

namespace Aktar\Exception;

/**
 * Dosya denetimden geçmedi: uzantısı izinli değil, adı güvensiz, boyutu büyük…
 *
 * QuarantineException'ın tersine mesaj kullanıcıya gösterilmek içindir: Türkçedir, yol ya da sunucu
 * ayrıntısı içermez. Programın karar vermesi için `reason` (sabit, makine okunur) kullanılır.
 */
final class RejectedException extends \RuntimeException implements AktarException
{
    public const EXTENSION_MISSING = 'extension_missing';
    public const EXTENSION_NOT_ALLOWED = 'extension_not_allowed';
    public const EXTENSION_DOUBLE = 'extension_double';

    public function __construct(
        public readonly string $reason,
        string $message,
        /** Reddedilen dosyanın temizlenmiş istemci adı (gösterim için). */
        public readonly ?string $clientName = null,
    ) {
        parent::__construct($message);
    }
}
