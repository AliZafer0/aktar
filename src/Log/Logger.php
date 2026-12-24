<?php

declare(strict_types=1);

namespace Aktar\Log;

/**
 * Kayıt arayüzü. Hattın her sonucu bir olay olarak buraya gelir.
 *
 * Uygulamalar kayıt yüzünden yüklemeyi bozmamalıdır: yazılamayan kayıt istisna atmaz, sessizce düşer
 * (JsonLinesLogger bunu PHP'nin hata günlüğüne bir kez bildirir).
 */
interface Logger
{
    public function log(Event $event): void;
}
