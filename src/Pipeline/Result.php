<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Reasons;
use Aktar\Upload\QuarantinedFile;

/** Bir dosyanın hattan çıkışı: kabul (karantinada, türü belli) ya da ret (neden, aşama, mesaj). */
final class Result
{
    private function __construct(
        /** Temizlenmiş istemci adı. */
        public readonly string $clientName,
        public readonly ?QuarantinedFile $file,
        public readonly ?string $type,
        public readonly ?string $reason,
        /** Kullanıcıya gösterilebilir Türkçe mesaj. */
        public readonly ?string $message,
        /** Reddeden aşama: yükleme, ad, boyut, karantina, imza ya da eklenen bir aşamanın adı. */
        public readonly ?string $stage,
        /** Yalnız sunucu günlüğü için teknik ayrıntı; toArray()'e girmez. */
        public readonly ?string $detail,
        /** @var array<string, string> */
        public readonly array $notes = [],
    ) {
    }

    public static function accepted(Inspection $i): self
    {
        return new self($i->file->clientName, $i->file, $i->type, null, null, null, null, $i->notes);
    }

    public static function rejected(string $clientName, string $reason, string $message, string $stage, ?string $detail = null): self
    {
        return new self($clientName, null, null, $reason, $message, $stage, $detail);
    }

    public function isAccepted(): bool
    {
        return $this->file !== null;
    }

    /**
     * İstemciye dönülebilecek biçim: yol, özet ve teknik ayrıntı içermez.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->file !== null) {
            return array_filter([
                'name' => $this->clientName,
                'status' => 'accepted',
                'id' => $this->file->id,
                'size' => $this->file->size,
                'type' => $this->type,
                'notes' => $this->notes ?: null,
            ], static fn ($v): bool => $v !== null);
        }
        return [
            'name' => $this->clientName,
            'status' => 'rejected',
            'reason' => $this->reason,
            'title' => Reasons::title((string) $this->reason),
            'message' => $this->message,
            'stage' => $this->stage,
        ];
    }
}
