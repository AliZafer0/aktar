<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Upload\QuarantinedFile;

/**
 * Karantinadaki bir dosyanın hattaki durumu. Aşamalar okur ve bulduklarını ekler:
 * imza aşaması `type`'ı yazar, sonrakiler (virüs taraması, görsel temizleme) `notes`'a not düşebilir.
 */
final class Inspection
{
    /** Algılanan MIME türü (imza aşamasından sonra dolu). */
    public ?string $type = null;

    /** @var array<string, string> aşama adı → kısa, kullanıcıya gösterilebilir not */
    public array $notes = [];

    public function __construct(
        public readonly QuarantinedFile $file,
        /** Extension::check'ten geçmiş, küçük harfli uzantı. */
        public readonly string $extension,
    ) {
    }
}
