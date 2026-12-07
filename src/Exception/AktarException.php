<?php

declare(strict_types=1);

namespace Aktar\Exception;

/**
 * Kitaplığın attığı bütün istisnaların ortak arayüzü.
 * Uygulama tek bir `catch (AktarException $e)` ile Aktar kaynaklı hataları ayırabilir.
 */
interface AktarException extends \Throwable
{
}
