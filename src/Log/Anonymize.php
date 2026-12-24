<?php

declare(strict_types=1);

namespace Aktar\Log;

/**
 * IP adresini kişiyi belirlemeyecek kadar kısaltır: IPv4'ün son baytı, IPv6'nın /48'den sonrası sıfırlanır.
 * Kötüye kullanımı ağ düzeyinde izlemeye yeter; tek bir aboneyi göstermez (KVKK'da veri en aza indirme).
 */
final class Anonymize
{
    private function __construct()
    {
    }

    public static function ip(mixed $ip): ?string
    {
        if (!is_string($ip) || $ip === '') {
            return null;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 4) {
            return inet_ntop(substr($bin, 0, 3) . "\0") ?: null;
        }
        // IPv4'ü taşıyan IPv6 (::ffff:a.b.c.d) IPv4 gibi kısaltılır.
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return inet_ntop(substr($bin, 12, 3) . "\0") ?: null;
        }
        return inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10)) ?: null;
    }
}
