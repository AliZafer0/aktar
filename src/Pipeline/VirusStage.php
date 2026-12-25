<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Log\Event;
use Aktar\Log\Logger;
use Aktar\Log\NullLogger;
use Aktar\Scan\ClamdClient;
use Aktar\Scan\ClamdException;
use Aktar\Support\Bytes;

/**
 * Virüs taraması aşaması: karantinadaki dosyayı clamd'ye akış olarak taratır.
 *
 *     $hat = (new Pipeline($config))->withStage(new VirusStage(new ClamdClient('unix:///var/run/clamav/clamd.ctl')));
 *     $hat = (new Pipeline($config))->withStage(VirusStage::detect(VirusStage::SKIP, logger: $logger));
 *
 * Bulaşık dosya `malware` nedeniyle reddedilir; mesajda imzanın adı geçer.
 *
 * Tarayıcıya ulaşılamazsa (soket yok, bağlantı reddedildi) ne olacağını `$whenUnavailable` belirler:
 *  - REJECT (öntanımlı): dosya alınmaz, hat `server_error` döner.
 *  - SKIP: dosya taranmadan alınır, günlüğe dosya kimliğiyle `scan.skipped` uyarısı yazılır. Kullanıcıya söylenmez,
 *    yoksa tarayıcının kapalı olduğu dışarıdan anlaşılır. Taranmayan dosyalar günlükten bulunup sonra taratılabilir.
 *
 * Atlama yalnız bağlanılamadığında olur. Zaman aşımı, clamd hatası ve bozuk yanıt her kipte `server_error`'dır:
 * tarayıcıyı yoracak bir dosya hazırlayıp taramayı atlatmak mümkün olmasın. Aynı nedenle `$maxBytes`'tan
 * (clamd'nin StreamMaxLength'i) büyük dosya taranmadan alınmaz, `scan_too_large` ile reddedilir.
 *
 * Bir kez ulaşılamayınca `$retryAfter` saniye boyunca yeniden bağlanmaya çalışılmaz; çok dosyalı istekte her
 * dosya bağlantı zaman aşımını beklemesin.
 *
 * Görsel temizlemeden önce eklenmesi önerilir: yeniden kodlanan görselde artık bulunacak bir şey kalmaz,
 * kullanıcıya da asıl dosyanın neden alınmadığı söylenebilir.
 */
final class VirusStage implements Stage
{
    public const REJECT = 'reject';
    public const SKIP = 'skip';

    private float $downUntil = 0.0;
    private int $skipped = 0;

    public function __construct(
        private readonly ?ClamdClient $clamd,
        private readonly string $whenUnavailable = self::REJECT,
        private readonly int $maxBytes = ClamdClient::DEFAULT_STREAM_MAX,
        private readonly float $retryAfter = 30.0,
        private readonly Logger $logger = new NullLogger(),
    ) {
        if ($whenUnavailable !== self::REJECT && $whenUnavailable !== self::SKIP) {
            throw new ConfigurationException('Virüs aşaması: tarayıcı yoksa ne yapılacağı VirusStage::REJECT ya da VirusStage::SKIP olmalı.');
        }
        if ($maxBytes < 1) {
            throw new ConfigurationException('Virüs aşaması: en büyük taranacak boyut pozitif olmalı.');
        }
        if ($retryAfter < 0 || !is_finite($retryAfter)) {
            throw new ConfigurationException('Virüs aşaması: yeniden deneme süresi sıfır ya da pozitif olmalı.');
        }
    }

    /**
     * Yaygın soket yollarını (`ClamdClient::COMMON_ADDRESSES`) sırayla dener, PING'e yanıt veren ilkini kullanır.
     * Hiçbiri yanıt vermezse aşama tarayıcısız kurulur: `$whenUnavailable` SKIP ise dosyalar taranmadan alınır.
     *
     * @param list<string> $addresses
     */
    public static function detect(
        string $whenUnavailable = self::REJECT,
        float $timeout = 30.0,
        array $addresses = ClamdClient::COMMON_ADDRESSES,
        int $maxBytes = ClamdClient::DEFAULT_STREAM_MAX,
        Logger $logger = new NullLogger(),
    ): self {
        foreach ($addresses as $address) {
            if ((new ClamdClient($address, min($timeout, 2.0)))->ping()) {
                return new self(new ClamdClient($address, $timeout), $whenUnavailable, $maxBytes, logger: $logger);
            }
        }
        $logger->log(new Event('scan.unavailable', Event::WARNING, ['tried' => array_values($addresses), 'mode' => $whenUnavailable]));
        return new self(null, $whenUnavailable, $maxBytes, logger: $logger);
    }

    public function name(): string
    {
        return 'virüs';
    }

    /** Kullanılan clamd adresi; tarayıcı bulunamadıysa null. */
    public function address(): ?string
    {
        return $this->clamd?->address;
    }

    /** Bu nesnenin ömründe taranmadan alınan dosya sayısı (SKIP kipinde). */
    public function skipped(): int
    {
        return $this->skipped;
    }

    public function inspect(Inspection $inspection): void
    {
        $file = $inspection->file;
        if ($file->size > $this->maxBytes) {
            throw new RejectedException(
                RejectedException::SCAN_TOO_LARGE,
                'Dosya virüs taraması için çok büyük. En çok ' . Bytes::format($this->maxBytes) . ' olabilir.',
                $file->clientName,
                "boyut {$file->size} > tarama sınırı {$this->maxBytes}",
            );
        }
        if ($this->clamd === null) {
            $this->unavailable($inspection, 'virüs tarayıcısı bulunamadı');
            return;
        }
        if (microtime(true) < $this->downUntil) {
            $this->unavailable($inspection, "virüs tarayıcısına az önce ulaşılamadı ({$this->clamd->address})");
            return;
        }
        try {
            $r = $this->clamd->scanFile($file->path);
        } catch (ClamdException $e) {
            if ($e->kind === ClamdException::SIZE_LIMIT) {
                throw new RejectedException(
                    RejectedException::SCAN_TOO_LARGE,
                    'Dosya virüs taraması için çok büyük.',
                    $file->clientName,
                    'clamd: ' . $e->getMessage(),
                );
            }
            if ($e->kind === ClamdException::UNAVAILABLE) {
                $this->downUntil = microtime(true) + $this->retryAfter;
                $this->unavailable($inspection, $e->getMessage());
                return;
            }
            throw $e; // zaman aşımı, clamd hatası, bozuk yanıt: atlanmaz
        }
        if ($r->infected) {
            throw new RejectedException(
                RejectedException::MALWARE,
                "Dosyada zararlı yazılım bulundu ({$r->signature}). Dosya silindi; kaynağından emin değilsen bilgisayarını da tarat.",
                $file->clientName,
                "clamd: {$r->signature}",
            );
        }
        $inspection->notes[$this->name()] = 'ClamAV ile tarandı, temiz.';
    }

    private function unavailable(Inspection $inspection, string $why): void
    {
        if ($this->whenUnavailable === self::REJECT) {
            throw new ClamdException(ClamdException::UNAVAILABLE, $why);
        }
        $this->skipped++;
        $this->logger->log(new Event('scan.skipped', Event::WARNING, [
            'id' => $inspection->file->id,
            'size' => $inspection->file->size,
            'why' => $why,
        ]));
    }
}
