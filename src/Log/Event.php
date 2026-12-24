<?php

declare(strict_types=1);

namespace Aktar\Log;

/**
 * Tek bir kayıt olayı: zaman, seviye, ad ve alanlar.
 *
 * Olay adları: `file.accepted`, `file.rejected`, `request.rejected`. Seviyeler: `info`, `warning`
 * (kullanıcı kaynaklı ret), `error` (sunucu kaynaklı ret: `server_error`).
 */
final class Event
{
    public const INFO = 'info';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    /** @param array<string, scalar|null|list<scalar>|array<string, scalar|null>> $fields */
    public function __construct(
        public readonly string $name,
        public readonly string $level,
        public readonly array $fields = [],
        public readonly \DateTimeImmutable $time = new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
    ) {
    }

    /** @return array<string, mixed> kayıt satırı: önce zaman, seviye, olay; sonra alanlar (boş alanlar yazılmaz) */
    public function toArray(): array
    {
        $out = ['time' => $this->time->format('Y-m-d\TH:i:s.vP'), 'level' => $this->level, 'event' => $this->name];
        foreach ($this->fields as $k => $v) {
            if ($v !== null && $v !== [] && !isset($out[$k])) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
