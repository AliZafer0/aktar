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
    public const TOO_LARGE = 'too_large';
    public const EMPTY_FILE = 'empty';
    public const PARTIAL = 'partial';
    public const NO_FILE = 'no_file';
    public const TOO_MANY = 'too_many';
    public const TOTAL_TOO_LARGE = 'total_too_large';
    /** Kullanıcının elinde olmayan sunucu sorunu (geçici dizin yok, diske yazılamadı…); ayrıntı `detail`'de. */
    public const SERVER_ERROR = 'server_error';

    public function __construct(
        public readonly string $reason,
        string $message,
        /** Reddedilen dosyanın temizlenmiş istemci adı (gösterim için). */
        public readonly ?string $clientName = null,
        /** Yalnız sunucu günlüğü için teknik ayrıntı; kullanıcıya gösterilmez. */
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }

    /** Sorun sunucuda mı (günlüğe yazılmalı, kullanıcının yapacağı bir şey yok)? */
    public function isServerFault(): bool
    {
        return $this->reason === self::SERVER_ERROR;
    }
}
