<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\QuarantineException;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Extension;
use Aktar\Inspect\Size;
use Aktar\Log\Anonymize;
use Aktar\Log\Event;
use Aktar\Log\Logger;
use Aktar\Log\NullLogger;
use Aktar\Support\ClientName;
use Aktar\Upload\Entry;
use Aktar\Upload\Quarantine;
use Aktar\Upload\QuarantinedFile;
use Aktar\Upload\UploadedFiles;

/**
 * Denetim hattı: bir isteğin dosyalarını sırayla denetler, karantinaya yazar ve her dosya için bir sonuç döner.
 *
 * Sıra ucuzdan pahalıya:
 * 1. **İstek:** gövde post_max_size'ı aştı mı, dosya sayısı ve toplam boyut sınırda mı. Geçmezse bütün istek reddedilir.
 * 2. **yükleme:** PHP'nin hata kodu (yarım, sınırı aşan, sunucu sorunu).
 * 3. **ad:** uzantı var mı, izinli mi, çift uzantı mı.
 * 4. **boyut:** bildirilen boyut; karantinadan sonra gerçek boyut yeniden denetlenir.
 * 5. **karantina:** web kökü dışına, rastgele adla, çalıştırma izni olmadan yazma.
 * 6. **imza** ve eklenen aşamalar (`withStage`): karantinadaki içerik üzerinde.
 *
 * Bir dosyanın reddi ötekileri durdurmaz. Karantinaya yazıldıktan sonra reddedilen dosya oradan silinir.
 * Bir aşamada beklenmedik bir hata olursa dosya `server_error` ile reddedilir; ayrıntı yalnız günlüğe gider.
 * Yapılandırma hatası (ConfigurationException) ise yutulmaz: geliştiricinin düzeltmesi gereken bir şeydir.
 *
 * Her sonuç `withLogger()` ile verilen kayıtçıya bir olay olarak gider (`file.accepted`, `file.rejected`,
 * `request.rejected`). Bir isteğin bütün olayları ve raporu aynı istek kimliğini taşır.
 */
final class Pipeline
{
    private readonly Quarantine $quarantine;

    /** @var list<Stage> */
    private array $stages;

    private Logger $logger;

    /**
     * @param array<string, list<string>> $extraTypes Signature::check'e iletilecek ek uzantı → MIME türleri
     */
    public function __construct(private readonly Config $config, ?Quarantine $quarantine = null, array $extraTypes = [])
    {
        $this->quarantine = $quarantine ?? new Quarantine($config);
        $this->stages = [new SignatureStage($extraTypes)];
        $this->logger = new NullLogger();
    }

    /** Sonuçları bu kayıtçıya yazan yeni bir hat döner. */
    public function withLogger(Logger $logger): self
    {
        $copy = clone $this;
        $copy->logger = $logger;
        return $copy;
    }

    /** İmzadan sonra çalışacak bir aşama ekler (yeni bir hat döner; özgün hat değişmez). */
    public function withStage(Stage $stage): self
    {
        $copy = clone $this;
        $copy->stages[] = $stage;
        return $copy;
    }

    /** @return list<string> aşamaların sırası (raporlar ve belgeler için) */
    public function stageNames(): array
    {
        return ['yükleme', 'ad', 'boyut', 'karantina', ...array_map(static fn (Stage $s): string => $s->name(), $this->stages)];
    }

    /**
     * Bir form isteğini işler.
     *
     * @param array<mixed> $files  $_FILES
     * @param array<mixed> $server $_SERVER
     * @param array<mixed> $post   $_POST
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini sınamak için
     */
    public function handleRequest(string $field, array $files, array $server, array $post, ?array $ini = null): Report
    {
        // Vekil arkasındaysan REMOTE_ADDR vekildir; güvendiğin vekilin başlığını kendin çözüp $server'a yaz.
        $context = ['ip' => Anonymize::ip($server['REMOTE_ADDR'] ?? null)];
        try {
            Size::checkPostOverflow($server, $files, $post, $ini);
        } catch (RejectedException $e) {
            $id = self::newRequestId();
            $this->logBatch($e, $context + ['request' => $id, 'content_length' => (int) ($server['CONTENT_LENGTH'] ?? 0)]);
            return new Report([], $e->reason, $e->getMessage(), $e->detail, $id);
        }
        $entries = is_array($files[$field] ?? null) ? UploadedFiles::from($files[$field]) : [];
        return $this->process($entries, $ini, $context);
    }

    /**
     * @param list<Entry> $entries
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini
     * @param array<string, scalar|null> $context her olaya eklenecek alanlar (ör. kullanıcı kimliği)
     */
    public function process(array $entries, ?array $ini = null, array $context = []): Report
    {
        $id = self::newRequestId();
        $context = ['request' => $id] + $context;
        if ($entries === []) {
            $e = new RejectedException(RejectedException::NO_FILE, 'Dosya seçilmedi.', '');
            $this->logBatch($e, $context);
            return new Report([], $e->reason, $e->getMessage(), null, $id);
        }
        $sizes = array_map(static fn (Entry $e): int => $e->size, $entries);
        try {
            Size::checkBatch($this->config, $sizes);
        } catch (RejectedException $e) {
            $this->logBatch($e, $context + ['files' => count($entries), 'total_size' => array_sum($sizes)]);
            return new Report([], $e->reason, $e->getMessage(), $e->detail, $id);
        }
        $results = [];
        foreach ($entries as $entry) {
            $started = hrtime(true);
            $result = $this->one($entry, $ini);
            $results[] = $result;
            $this->logResult($result, $entry, $context, (hrtime(true) - $started) / 1e6);
        }
        return new Report($results, requestId: $id);
    }

    private static function newRequestId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** @param array<string, mixed> $context */
    private function logBatch(RejectedException $e, array $context): void
    {
        $this->logger->log(new Event('request.rejected', Event::WARNING, $context + ['reason' => $e->reason, 'detail' => $e->detail]));
    }

    /** @param array<string, mixed> $context */
    private function logResult(Result $r, Entry $entry, array $context, float $ms): void
    {
        $common = ['name' => $r->clientName, 'duration_ms' => round($ms, 2)];
        if ($r->isAccepted()) {
            $this->logger->log(new Event('file.accepted', Event::INFO, $context + $common + [
                'id' => $r->file?->id,
                'type' => $r->type,
                'size' => $r->file?->size,
                'sha256' => $r->file?->sha256,
                'notes' => $r->notes,
            ]));
            return;
        }
        $level = $r->reason === RejectedException::SERVER_ERROR ? Event::ERROR : Event::WARNING;
        $this->logger->log(new Event('file.rejected', $level, $context + $common + [
            'reason' => $r->reason,
            'stage' => $r->stage,
            'size' => $entry->size,
            'detail' => $r->detail,
        ]));
    }

    /** @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini */
    private function one(Entry $entry, ?array $ini): Result
    {
        $name = ClientName::clean($entry->clientName);
        $stage = 'yükleme';
        $stored = null;
        $inspection = null;
        try {
            Size::checkUploadError($this->config, $entry->error, $name, $ini);
            $stage = 'ad';
            $extension = Extension::check($this->config, $name);
            $stage = 'boyut';
            Size::checkFile($this->config, $entry->size, $name, $ini);
            $stage = 'karantina';
            $stored = $this->store($entry, $name);
            $stage = 'boyut';
            Size::checkFile($this->config, $stored->size, $name, $ini); // bildirilen değil, yazılan boyut
            $inspection = new Inspection($stored, $extension, $this->quarantine);
            foreach ($this->stages as $s) {
                $stage = $s->name();
                $s->inspect($inspection);
            }
            return Result::accepted($inspection);
        } catch (RejectedException $e) {
            $this->discard($inspection?->file ?? $stored); // içerik değiştiyse güncel dosya
            return Result::rejected($name, $e->reason, $e->getMessage(), $stage, $e->detail);
        } catch (QuarantineException $e) {
            $this->discard($inspection?->file ?? $stored); // içerik değiştiyse güncel dosya
            if ($e->getCode() === QuarantineException::TOO_LARGE) {
                $max = \Aktar\Support\Bytes::format($this->config->effectiveMaxFileSize($ini));
                return Result::rejected($name, RejectedException::TOO_LARGE, "Dosya çok büyük. En çok $max olabilir.", $stage, $e->getMessage());
            }
            return Result::rejected($name, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.', $stage, $e->getMessage());
        } catch (ConfigurationException $e) {
            $this->discard($inspection?->file ?? $stored); // içerik değiştiyse güncel dosya
            throw $e;
        } catch (\Throwable $e) {
            $this->discard($inspection?->file ?? $stored); // içerik değiştiyse güncel dosya
            return Result::rejected($name, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an denetleyemiyor. Biraz sonra yeniden dene.', $stage, $e::class . ': ' . $e->getMessage());
        }
    }

    private function store(Entry $entry, string $name): QuarantinedFile
    {
        return $entry->uploaded
            ? $this->quarantine->storeUpload($entry->tmpPath, $name)
            : $this->quarantine->storeLocal($entry->tmpPath, $name);
    }

    private function discard(?QuarantinedFile $file): void
    {
        if ($file !== null) {
            $this->quarantine->remove($file->id);
        }
    }
}
