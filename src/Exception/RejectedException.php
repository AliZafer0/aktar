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
    /** İçerik (imza) uzantıyla uyuşmuyor. */
    public const SIGNATURE_MISMATCH = 'signature_mismatch';
    /** İçerik çalıştırılabilir: program, betik ya da metin içinde PHP etiketi. */
    public const SIGNATURE_EXECUTABLE = 'signature_executable';
    /** Görsel çözülemedi (bozuk ya da GD'nin okuyamadığı bir alt biçim). */
    public const IMAGE_UNREADABLE = 'image_unreadable';
    /** Hareketli görsel ve ayar ya da biçim bunu kabul etmiyor. */
    public const IMAGE_ANIMATED = 'image_animated';
    /** Görselin en × boyu sınırı ya da sunucunun açabileceği belleği aşıyor (piksel bombası). */
    public const IMAGE_TOO_LARGE = 'image_too_large';
    /** Virüs tarayıcısı (ClamAV) dosyada zararlı yazılım imzası buldu. */
    public const MALWARE = 'malware';
    public const SCAN_TOO_LARGE = 'scan_too_large';
    /** HTML belgesi ayrıştırılamadı ya da boyut, öğe sayısı veya derinlik sınırını aştı. */
    public const HTML_UNREADABLE = 'html_unreadable';
    /** HTML'de betik ya da etkin içerik var ve aşama bu durumda reddetmeye ayarlı. */
    public const HTML_UNSAFE = 'html_unsafe';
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
