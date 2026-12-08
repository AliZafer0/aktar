<?php

declare(strict_types=1);

namespace Aktar\Support;

use Aktar\Exception\ConfigurationException;

/**
 * Dizin yollarını karşılaştırılabilir hale getirir. Var olan yollar `realpath` ile çözülür
 * (bağlantılar ve `..` hileleri böylece görünür olur); henüz olmayanlar metin olarak sadeleştirilir.
 */
final class Path
{
    private function __construct()
    {
    }

    /** @throws ConfigurationException */
    public static function normalize(string $path, string $field): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new ConfigurationException("$field: boş ya da geçersiz yol");
        }
        if (!self::isAbsolute($path)) {
            throw new ConfigurationException("$field: mutlak yol olmalı (\"$path\" göreli)");
        }
        $real = realpath($path);
        if ($real !== false) {
            return rtrim(str_replace('\\', '/', $real), '/') ?: '/';
        }

        // Var olmayan yol: en yakın var olan üst dizini çöz, kalanını ekle.
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)(/.*)$#', $path, $m)) {
            [$prefix, $path] = [$m[1], $m[2]];
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $rest = [];
        while ($parts !== []) {
            $real = realpath($prefix . '/' . implode('/', $parts));
            if ($real !== false) {
                $base = rtrim(str_replace('\\', '/', $real), '/');
                return $base . '/' . implode('/', $rest);
            }
            array_unshift($rest, array_pop($parts));
        }
        return $prefix . '/' . implode('/', $rest);
    }

    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }

    /** `$child`, `$parent`'ın kendisi ya da altında mı? İkisi de normalize edilmiş olmalı. */
    public static function isWithin(string $child, string $parent): bool
    {
        $parent = rtrim($parent, '/');
        return $child === $parent || $parent === '' || str_starts_with($child, $parent . '/');
    }
}
