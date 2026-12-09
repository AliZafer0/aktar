<?php

declare(strict_types=1);

namespace Aktar\Support;

/**
 * Tarayıcının gönderdiği dosya adı. Yalnız gösterim ve kayıt içindir: diskteki ad hiçbir zaman bundan
 * türetilmez. Yol parçaları, denetim karakterleri ve geçersiz UTF-8 atılır, uzunluk sınırlanır.
 */
final class ClientName
{
    public const MAX_BYTES = 255;

    private function __construct()
    {
    }

    public static function clean(string $name): string
    {
        // Yalnız son parça: "../../etc/passwd" → "passwd", "C:\\Users\\a\\b.png" → "b.png"
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        if ($slash !== false) {
            $name = substr($name, $slash + 1);
        }
        if (!preg_match('//u', $name)) {
            // Geçersiz UTF-8: ASCII dışını soru işaretiyle değiştir.
            $name = (string) preg_replace('/[^\x20-\x7E]/', '?', $name);
        }
        // Denetim karakterleri, yön değiştiriciler (U+202A–U+202E, U+2066–U+2069: "gpj.exe" hilesi)
        $name = (string) preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '', $name);
        $name = trim($name, " .\t");
        if (strlen($name) > self::MAX_BYTES) {
            preg_match('/^.{0,' . self::MAX_BYTES . '}/su', $name, $m);
            $name = $m[0];
            while (strlen($name) > self::MAX_BYTES) {
                $name = (string) preg_replace('/.$/su', '', $name);
            }
        }
        return $name === '' ? 'adsiz' : $name;
    }
}
