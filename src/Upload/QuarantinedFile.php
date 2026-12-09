<?php

declare(strict_types=1);

namespace Aktar\Upload;

/** Karantinadaki bir dosya. Değişmez; diskteki ad (`id`) rastgeledir, istemcinin verdiği ad ayrıca tutulur. */
final class QuarantinedFile
{
    public function __construct(
        /** 32 karakterlik onaltılık rastgele kimlik; diskteki dosya adı da budur (uzantısız). */
        public readonly string $id,
        public readonly string $path,
        public readonly int $size,
        /** İçeriğin SHA-256 özeti (onaltılık). */
        public readonly string $sha256,
        /** Temizlenmiş istemci adı; yalnız gösterim ve kayıt için. */
        public readonly string $clientName,
        public readonly \DateTimeImmutable $storedAt,
    ) {
    }
}
