<?php

declare(strict_types=1);

namespace Aktar\Log;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Support\Path;

/**
 * JSON Lines günlüğü: her olay tek satırda bir JSON nesnesi. `jq`, Loki, Vector gibi araçlar doğrudan okur.
 *
 *     {"time":"2026-12-24T21:04:05.120+00:00","level":"warning","event":"file.rejected","request":"9f…","reason":"signature_mismatch",…}
 *
 * - Satır kırma enjeksiyonu olmaz: istemcinin verdiği addaki satır sonu ve denetim karakterleri JSON'da kaçırılır;
 *   geçersiz UTF-8 yerine U+FFFD yazılır.
 * - Aynı anda yazan istekler satırları karıştırmaz: yazma ve döndürme ayrı bir kilit dosyasıyla sıraya girer.
 * - Boyut sınırı aşılınca döndürülür: `aktar.jsonl` → `aktar.jsonl.1` → … → `aktar.jsonl.{keep}` (en eskisi silinir).
 * - Kayıt yazılamazsa (disk dolu, izin) istisna atılmaz; yükleme sürer. Sorun PHP'nin hata günlüğüne bir kez
 *   yazılır ve `lastError()` ile okunabilir (sağlık denetimi için).
 * - Yanlış kurulum ise hemen görünür: göreli yol, var olmayan dizin ya da web kökünün içindeki dosya
 *   (günlükte istemci adları ve ayrıntılar var) `ConfigurationException` atar.
 */
final class JsonLinesLogger implements Logger
{
    private readonly string $path;
    private ?string $lastError = null;
    private bool $reported = false;

    public function __construct(
        string $path,
        private readonly int $maxBytes = 10 * 1024 * 1024,
        private readonly int $keep = 5,
        ?Config $config = null,
        private readonly int $fileMode = 0640,
    ) {
        if (!Path::isAbsolute($path)) {
            throw new ConfigurationException("günlük: mutlak yol olmalı (\"$path\" göreli)");
        }
        $this->path = Path::normalize($path, 'günlük');
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            throw new ConfigurationException("günlük: dizin yok ($dir)");
        }
        if ($config?->documentRoot !== null && Path::isWithin($this->path, $config->documentRoot)) {
            throw new ConfigurationException('günlük: web kökünün içinde olamaz; tarayıcıdan okunabilir');
        }
        if ($maxBytes !== 0 && $maxBytes < 1024) {
            throw new ConfigurationException('günlük: boyut sınırı en az 1 KB olmalı (0 = döndürme yok)');
        }
        if ($keep < 1 || $keep > 100) {
            throw new ConfigurationException('günlük: saklanacak eski dosya sayısı 1 ile 100 arasında olmalı');
        }
        if ($fileMode & 0111 || $fileMode & 0002) {
            throw new ConfigurationException('günlük: dosya izni çalıştırılabilir ya da herkese yazılabilir olamaz');
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function log(Event $event): void
    {
        $line = json_encode(
            $event->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        );
        if ($line === false) {
            $this->fail('olay JSON\'a çevrilemedi: ' . json_last_error_msg());
            return;
        }
        $line .= "\n";
        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            $this->fail('kilit dosyası açılamadı: ' . $this->path . '.lock');
            return;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                $this->fail('kilit alınamadı');
                return;
            }
            clearstatcache(true, $this->path);
            $size = is_file($this->path) ? (int) filesize($this->path) : 0;
            if ($this->maxBytes > 0 && $size > 0 && $size + strlen($line) > $this->maxBytes) {
                $this->rotate();
                $size = 0;
            }
            $new = $size === 0 && !is_file($this->path);
            if (@file_put_contents($this->path, $line, FILE_APPEND) !== strlen($line)) {
                $this->fail('yazılamadı: ' . (error_get_last()['message'] ?? $this->path));
                return;
            }
            if ($new) {
                @chmod($this->path, $this->fileMode);
            }
            $this->lastError = null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function rotate(): void
    {
        @unlink("$this->path.$this->keep");
        for ($i = $this->keep - 1; $i >= 1; $i--) {
            if (is_file("$this->path.$i")) {
                @rename("$this->path.$i", "$this->path." . ($i + 1));
            }
        }
        @rename($this->path, "$this->path.1");
    }

    private function fail(string $why): void
    {
        $this->lastError = $why;
        if (!$this->reported) {
            $this->reported = true;
            error_log("[aktar] günlük: $why");
        }
    }
}
