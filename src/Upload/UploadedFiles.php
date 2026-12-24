<?php

declare(strict_types=1);

namespace Aktar\Upload;

/**
 * `$_FILES` alanını düz bir Entry listesine çevirir.
 *
 * PHP çoklu yüklemede (`name="dosya[]"`, `name="belge[on][]"`) her özelliği ayrı bir dizide verir:
 * `name[0]`, `tmp_name[0]`… Bu sınıf onları dosya başına birleştirir. Çoklu alanda boş bırakılan yuvalar
 * (UPLOAD_ERR_NO_FILE) atılır; hiç dosya seçilmemişse liste boş döner.
 */
final class UploadedFiles
{
    private function __construct()
    {
    }

    /**
     * @param array<mixed> $field `$_FILES['alan']`
     * @return list<Entry>
     */
    public static function from(array $field): array
    {
        if (!isset($field['name'], $field['tmp_name'], $field['error'])) {
            return [];
        }
        $out = [];
        self::walk($field['name'], $field['tmp_name'], $field['size'] ?? [], $field['error'], $out);
        return array_values(array_filter($out, static fn (Entry $e): bool => $e->error !== UPLOAD_ERR_NO_FILE));
    }

    /** @param list<Entry> $out */
    private static function walk(mixed $name, mixed $tmp, mixed $size, mixed $error, array &$out): void
    {
        if (is_array($name)) {
            foreach ($name as $k => $n) {
                self::walk($n, is_array($tmp) ? ($tmp[$k] ?? '') : '', is_array($size) ? ($size[$k] ?? 0) : 0, is_array($error) ? ($error[$k] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE, $out);
            }
            return;
        }
        // Biçimi bozuk alan (ad metin ama öteki dizi gibi) bir yükleme sayılmaz.
        if (!is_string($name) || !is_string($tmp) || is_array($error) || is_array($size)) {
            return;
        }
        $out[] = new Entry($name, $tmp, max(0, (int) $size), (int) $error);
    }
}
