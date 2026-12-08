<?php

declare(strict_types=1);

namespace Aktar\Support;

use Aktar\Exception\ConfigurationException;

/**
 * Bayt büyüklükleri: `10M`, `512K`, `1.5G`, `2048` gibi yazımları sayıya, sayıyı okunur metne çevirir.
 * Birimler 1024 tabanlıdır (php.ini ile aynı): K = 1024, M = 1024², G = 1024³.
 */
final class Bytes
{
    private const UNITS = ['' => 1, 'B' => 1, 'K' => 1024, 'KB' => 1024, 'M' => 1048576, 'MB' => 1048576, 'G' => 1073741824, 'GB' => 1073741824];

    private function __construct()
    {
    }

    /** @throws ConfigurationException */
    public static function parse(int|string $value, string $field = 'boyut'): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new ConfigurationException("$field: negatif olamaz");
            }
            return $value;
        }
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMG]?B?)\s*$/i', $value, $m)) {
            throw new ConfigurationException("$field: \"$value\" anlaşılamadı; 2048, 512K, 10M ya da 1G gibi yaz");
        }
        $bytes = (float) $m[1] * self::UNITS[strtoupper($m[2])];
        if ($bytes >= PHP_INT_MAX) {
            throw new ConfigurationException("$field: çok büyük");
        }
        return (int) floor($bytes);
    }

    /**
     * php.ini değerini bayta çevirir (`upload_max_filesize`, `post_max_size`). Boş, `0` ya da `-1` sınırsız: null.
     * php.ini kuralları biraz farklıdır: yalnız son harf birimdir, geçersiz metin baştaki sayıya indirgenir.
     */
    public static function fromIni(string|false $value): ?int
    {
        if ($value === false) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || $value === '0' || $value === '-1') {
            return null;
        }
        $unit = strtoupper(substr($value, -1));
        $n = (int) $value;
        $bytes = match ($unit) {
            'K' => $n * 1024,
            'M' => $n * 1048576,
            'G' => $n * 1073741824,
            default => $n,
        };
        return $bytes > 0 ? $bytes : null;
    }

    public static function format(int $bytes): string
    {
        foreach (['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                $n = $bytes / $size;
                return str_replace('.', ',', (string) round($n, $n < 10 ? 1 : 0)) . " $unit";
            }
        }
        return "$bytes B";
    }
}
