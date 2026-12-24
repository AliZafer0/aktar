<?php

declare(strict_types=1);

namespace Aktar\Upload;

/**
 * Hatta girecek tek dosya: istemcinin adı, geçici yol, bildirilen boyut ve PHP'nin yükleme hata kodu.
 *
 * `uploaded` doğruysa yol `is_uploaded_file` ile doğrulanır (`$_FILES`'tan gelenler hep böyledir).
 * Yanlış yalnız sunucuda zaten duran dosyalar içindir (komut satırından içe aktarma, testler); kullanıcının
 * verdiği bir yolla asla kurulmamalı.
 */
final class Entry
{
    public function __construct(
        public readonly string $clientName,
        public readonly string $tmpPath,
        public readonly int $size,
        public readonly int $error = UPLOAD_ERR_OK,
        public readonly bool $uploaded = true,
    ) {
    }
}
