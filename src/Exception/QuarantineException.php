<?php

declare(strict_types=1);

namespace Aktar\Exception;

/**
 * Dosya karantinaya yazılamadı: dizin güvensiz, disk dolu, dosya sınırı aştı ya da kaynak okunamadı.
 * Mesaj sunucu günlüğü içindir; kullanıcıya olduğu gibi gösterilmemeli (yol içerebilir).
 */
final class QuarantineException extends \RuntimeException implements AktarException
{
    public const UNSAFE_DIRECTORY = 1;
    public const NOT_UPLOADED = 2;
    public const TOO_LARGE = 3;
    public const READ_FAILED = 4;
    public const WRITE_FAILED = 5;
    public const INVALID_ID = 6;
}
