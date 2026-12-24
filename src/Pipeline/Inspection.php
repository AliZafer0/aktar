<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Upload\Quarantine;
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
        /** Karantinadaki dosya. Aşamalar doğrudan yazmaz; içeriği değiştiren aşama replaceContent() çağırır. */
        public QuarantinedFile $file,
        /** Extension::check'ten geçmiş, küçük harfli uzantı. */
        public readonly string $extension,
        private readonly ?Quarantine $quarantine = null,
    ) {
    }

    /**
     * Dosyanın içeriğini değiştirir (ör. yeniden kodlanmış görsel). Yeni içerik karantinaya yeni bir dosya
     * olarak, aynı güvenlik denetimleri ve boyut sınırıyla yazılır; eskisi silinir. Kimlik, boyut ve özet yenilenir.
     *
     * @throws \Aktar\Exception\QuarantineException
     */
    public function replaceContent(string $bytes): void
    {
        if ($this->quarantine === null) {
            throw new \LogicException('Bu denetimin karantinası yok; içerik değiştirilemez.');
        }
        $this->file = $this->quarantine->replace($this->file, $bytes);
    }
}
