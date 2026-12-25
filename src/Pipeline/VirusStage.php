<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Exception\RejectedException;
use Aktar\Scan\ClamdClient;

/**
 * Virüs taraması aşaması: karantinadaki dosyayı clamd'ye akış olarak taratır.
 *
 *     $hat = (new Pipeline($config))->withStage(new VirusStage(new ClamdClient('unix:///var/run/clamav/clamd.ctl')));
 *
 * Bulaşık dosya `malware` nedeniyle reddedilir; mesajda imzanın adı geçer. Tarama yapılamazsa (clamd kapalı,
 * zaman aşımı, sınır) dosya alınmaz: hat bunu `server_error` olarak bildirir, ayrıntı günlüğe yazılır.
 * Görsel temizlemeden önce eklenmesi önerilir: yeniden kodlanan görselde artık bulunacak bir şey kalmaz,
 * kullanıcıya da asıl dosyanın neden alınmadığı söylenebilir.
 */
final class VirusStage implements Stage
{
    public function __construct(private readonly ClamdClient $clamd)
    {
    }

    public function name(): string
    {
        return 'virüs';
    }

    public function inspect(Inspection $inspection): void
    {
        $r = $this->clamd->scanFile($inspection->file->path);
        if ($r->infected) {
            throw new RejectedException(
                RejectedException::MALWARE,
                "Dosyada zararlı yazılım bulundu ({$r->signature}). Dosya silindi; kaynağından emin değilsen bilgisayarını da tarat.",
                $inspection->file->clientName,
                "clamd: {$r->signature}",
            );
        }
        $inspection->notes[$this->name()] = 'ClamAV ile tarandı, temiz.';
    }
}
