<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Reasons;

/** Bir isteğin bütün dosyaları için hattın raporu. */
final class Report
{
    /**
     * @param list<Result> $results
     * @param ?string $batchReason bütün istek reddedildiyse nedeni (çok dosya, toplam büyük, dosya yok)
     */
    public function __construct(
        public readonly array $results,
        public readonly ?string $batchReason = null,
        public readonly ?string $batchMessage = null,
        public readonly ?string $batchDetail = null,
        /** İstek kimliği: günlükteki satırlarla eşleşir; kullanıcı destek isterken bunu verir. */
        public readonly ?string $requestId = null,
    ) {
    }

    /** @return list<Result> */
    public function accepted(): array
    {
        return array_values(array_filter($this->results, static fn (Result $r): bool => $r->isAccepted()));
    }

    /** @return list<Result> */
    public function rejected(): array
    {
        return array_values(array_filter($this->results, static fn (Result $r): bool => !$r->isAccepted()));
    }

    /** "accepted" (hepsi), "partial" (bir kısmı) ya da "rejected" (hiçbiri). */
    public function status(): string
    {
        $a = count($this->accepted());
        return match (true) {
            $this->batchReason !== null || $a === 0 => 'rejected',
            $a === count($this->results) => 'accepted',
            default => 'partial',
        };
    }

    /**
     * API için durum kodu. Bir kısmı geçtiyse 200 (ayrıntı gövdede); hiçbiri geçmediyse ilk reddin kodu,
     * ama sunucu hatası kullanıcı hatalarının önüne geçmez: aynı istekte ikisi varsa kullanıcıya düzeltebileceği söylenir.
     */
    public function httpStatus(): int
    {
        if ($this->batchReason !== null) {
            return Reasons::http($this->batchReason);
        }
        if ($this->accepted() !== []) {
            return 200;
        }
        $reasons = array_map(static fn (Result $r): string => (string) $r->reason, $this->rejected());
        $userFixable = array_values(array_filter($reasons, static fn (string $r): bool => Reasons::describe($r)['fix']));
        return Reasons::http($userFixable[0] ?? $reasons[0] ?? 'no_file');
    }

    /** @return array<string, mixed> istemciye dönülebilecek rapor */
    public function toArray(): array
    {
        $out = [
            'status' => $this->status(),
            'accepted' => count($this->accepted()),
            'rejected' => count($this->rejected()),
            'files' => array_map(static fn (Result $r): array => $r->toArray(), $this->results),
        ];
        if ($this->batchReason !== null) {
            $out['reason'] = $this->batchReason;
            $out['title'] = Reasons::title($this->batchReason);
            $out['message'] = $this->batchMessage;
        }
        if ($this->requestId !== null) {
            $out['request'] = $this->requestId;
        }
        return $out;
    }

    /**
     * Sunucu günlüğü için satırlar: teknik ayrıntı ve karantina kimliği burada, kullanıcı mesajı yok.
     *
     * @return list<string>
     */
    public function logLines(): array
    {
        $esc = static fn (string $s): string => addcslashes($s, "\0..\37\"\\");
        $lines = [];
        if ($this->batchReason !== null) {
            $lines[] = sprintf('aktar istek reddedildi neden=%s%s', $this->batchReason, $this->batchDetail ? ' ayrinti="' . $esc($this->batchDetail) . '"' : '');
        }
        foreach ($this->results as $r) {
            $lines[] = $r->isAccepted()
                ? sprintf('aktar kabul id=%s tur=%s boyut=%d ad="%s"', $r->file?->id, $r->type ?? '-', $r->file?->size ?? 0, $esc($r->clientName))
                : sprintf('aktar ret neden=%s asama=%s ad="%s"%s', $r->reason, $r->stage, $esc($r->clientName), $r->detail ? ' ayrinti="' . $esc($r->detail) . '"' : '');
        }
        return $lines;
    }
}
