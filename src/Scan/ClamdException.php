<?php

declare(strict_types=1);

namespace Aktar\Scan;

use Aktar\Exception\AktarException;

/**
 * clamd ile konuşulamadı ya da tarama tamamlanamadı. Dosyanın temiz olduğu anlamına gelmez.
 * `kind` neyin ters gittiğini söyler; mesaj yalnız günlük içindir (soket yolu ve clamd yanıtı içerebilir).
 */
final class ClamdException extends \RuntimeException implements AktarException
{
    /** Sokete bağlanılamadı: clamd çalışmıyor, yol yanlış ya da izin yok. */
    public const UNAVAILABLE = 'unavailable';
    /** clamd zamanında yanıt vermedi (yükte, imza güncellemesinde ya da takılmış). */
    public const TIMEOUT = 'timeout';
    /** Dosya clamd'nin StreamMaxLength sınırını aşıyor. */
    public const SIZE_LIMIT = 'size_limit';
    /** clamd bir hata bildirdi (bellek, okunamayan veri…). */
    public const ERROR = 'error';
    /** Yanıt anlaşılamadı ya da bağlantı yarıda kesildi. */
    public const PROTOCOL = 'protocol';

    public function __construct(public readonly string $kind, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
