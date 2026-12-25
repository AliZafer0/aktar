<?php

declare(strict_types=1);

namespace Aktar\Scan;

/** Bir clamd taramasının sonucu. Tarama yapılamadıysa sonuç yerine ClamdException atılır. */
final class ScanResult
{
    public function __construct(
        public readonly bool $infected,
        /** Bulunan imzanın adı (ör. "Eicar-Test-Signature"); temizse null. Gösterim için süzülmüştür. */
        public readonly ?string $signature,
        /** Taranan bayt sayısı. */
        public readonly int $bytes,
    ) {
    }
}
