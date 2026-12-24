<?php

declare(strict_types=1);

namespace Aktar\Pipeline;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\QuarantineException;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Extension;
use Aktar\Inspect\Size;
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
 */
final class Pipeline
{
    private readonly Quarantine $quarantine;

    /** @var list<Stage> */
    private array $stages;

    /**
     * @param array<string, list<string>> $extraTypes Signature::check'e iletilecek ek uzantı → MIME türleri
     */
    public function __construct(private readonly Config $config, ?Quarantine $quarantine = null, array $extraTypes = [])
    {
        $this->quarantine = $quarantine ?? new Quarantine($config);
        $this->stages = [new SignatureStage($extraTypes)];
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
        try {
            Size::checkPostOverflow($server, $files, $post, $ini);
        } catch (RejectedException $e) {
            return new Report([], $e->reason, $e->getMessage(), $e->detail);
        }
        $entries = is_array($files[$field] ?? null) ? UploadedFiles::from($files[$field]) : [];
        return $this->process($entries, $ini);
    }

    /**
     * @param list<Entry> $entries
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini
     */
    public function process(array $entries, ?array $ini = null): Report
    {
        if ($entries === []) {
            return new Report([], RejectedException::NO_FILE, 'Dosya seçilmedi.');
        }
        try {
            Size::checkBatch($this->config, array_map(static fn (Entry $e): int => $e->size, $entries));
        } catch (RejectedException $e) {
            return new Report([], $e->reason, $e->getMessage(), $e->detail);
        }
        return new Report(array_map(fn (Entry $e): Result => $this->one($e, $ini), $entries));
    }

    /** @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini */
    private function one(Entry $entry, ?array $ini): Result
    {
        $name = ClientName::clean($entry->clientName);
        $stage = 'yükleme';
        $stored = null;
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
            $inspection = new Inspection($stored, $extension);
            foreach ($this->stages as $s) {
                $stage = $s->name();
                $s->inspect($inspection);
            }
            return Result::accepted($inspection);
        } catch (RejectedException $e) {
            $this->discard($stored);
            return Result::rejected($name, $e->reason, $e->getMessage(), $stage, $e->detail);
        } catch (QuarantineException $e) {
            $this->discard($stored);
            if ($e->getCode() === QuarantineException::TOO_LARGE) {
                $max = \Aktar\Support\Bytes::format($this->config->effectiveMaxFileSize($ini));
                return Result::rejected($name, RejectedException::TOO_LARGE, "Dosya çok büyük. En çok $max olabilir.", $stage, $e->getMessage());
            }
            return Result::rejected($name, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.', $stage, $e->getMessage());
        } catch (ConfigurationException $e) {
            $this->discard($stored);
            throw $e;
        } catch (\Throwable $e) {
            $this->discard($stored);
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
