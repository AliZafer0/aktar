<?php

declare(strict_types=1);

namespace Aktar\Exception;

/** Geçersiz ya da eksik ayar: kurulum hatasıdır, kullanıcının yüklediği dosyayla ilgisi yoktur. */
final class ConfigurationException extends \InvalidArgumentException implements AktarException
{
}
