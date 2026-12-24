<?php

declare(strict_types=1);

namespace Aktar\Upload;

use Aktar\Config;
use Aktar\Exception\QuarantineException;
use Aktar\Support\Bytes;
use Aktar\Support\ClientName;

/**
 * Karantina: her dosyanın denetlenmeden önce yazıldığı yer.
 *
 * Kurallar:
 * - **Web kökü dışında.** Config bunu kurulurken denetler; burada her yazmadan önce yollar yeniden
 *   çözülür. Dizin sonradan bir sembolik bağlantıyla değiştirilmişse ya da herkese yazılabilirse yazılmaz.
 * - **Rastgele ad.** Diskteki ad 128 bitlik rastgele bir kimliktir, uzantısı yoktur. İstemcinin verdiği ad
 *   yola hiç girmez; böylece `../`, çift uzantı ya da `.htaccess` gibi adlar bir şey değiştiremez ve sunucu
 *   dosyaya uzantısından bir işleyici bağlayamaz. Dosyalar kimliğin ilk iki karakteriyle alt dizinlere dağılır.
 * - **Çalıştırma izni yok.** Dosya `file_mode` ile (varsayılan 0640) oluşturulur; içerik yazılmadan önce
 *   izin verilir, yazdıktan sonra yeniden denetlenir. umask ne olursa olsun çalıştırma biti kalmaz.
 * - **Üzerine yazma yok, bağlantıya yazma yok.** Yolda bir dosya ya da sembolik bağlantı varsa yeni kimlik
 *   denenir. Dosya `x` kipinde açılır; PHP bu kipte bile bağlantıyı izleyebildiği için açılan tanıtıcının
 *   yoldaki normal dosyayla aynı inode olduğu ayrıca doğrulanır, değilse hiçbir şey yazılmaz.
 * - **Yarım dosya kalmaz.** Sınır aşılırsa, okuma ya da yazma bozulursa yazılan parça silinir.
 *   Kopyalarken `max_file_size` sayılır; PHP'nin sınırı daha büyük olsa bile disk dolmaz.
 */
final class Quarantine
{
    private const CHUNK = 65536;
    private const ATTEMPTS = 3;

    /** @var \Closure(): string */
    private \Closure $newId;

    /**
     * @param (\Closure(): string)|null $idGenerator yalnız testler için; varsayılan random_bytes(16)
     */
    public function __construct(private readonly Config $config, ?\Closure $idGenerator = null)
    {
        $this->newId = $idGenerator ?? static fn (): string => bin2hex(random_bytes(16));
    }

    /**
     * PHP'nin aldığı yüklemeyi (`$_FILES[...]['tmp_name']`) karantinaya yazar.
     * Yol gerçekten bu istekte yüklenmiş bir dosya değilse (`is_uploaded_file`) reddedilir; böylece
     * değiştirilmiş bir form `/etc/passwd` gibi bir yolu "yüklenmiş" gösteremez.
     *
     * @throws QuarantineException
     */
    public function storeUpload(string $tmpPath, string $clientName): QuarantinedFile
    {
        if (!is_uploaded_file($tmpPath)) {
            throw new QuarantineException('yüklenmiş bir dosya değil (is_uploaded_file)', QuarantineException::NOT_UPLOADED);
        }
        return $this->storeLocal($tmpPath, $clientName);
    }

    /**
     * Sunucudaki bir dosyayı karantinaya kopyalar (komut satırından içe aktarma). Yol güvenilir olmalı;
     * kullanıcıdan gelen yükleme için storeUpload kullan.
     *
     * @throws QuarantineException
     */
    public function storeLocal(string $path, string $clientName): QuarantinedFile
    {
        $in = is_file($path) ? @fopen($path, 'rb') : false;
        if ($in === false) {
            throw new QuarantineException('kaynak dosya okunamadı', QuarantineException::READ_FAILED);
        }
        try {
            return $this->storeStream($in, $clientName);
        } finally {
            fclose($in);
        }
    }

    /**
     * Bir akışı (örneğin parça parça gelen yükleme ya da php://input) karantinaya yazar.
     *
     * @param resource $stream
     * @throws QuarantineException
     */
    public function storeStream($stream, string $clientName): QuarantinedFile
    {
        if (!is_resource($stream)) {
            throw new QuarantineException('geçersiz akış', QuarantineException::READ_FAILED);
        }
        $dir = $this->directory();

        for ($attempt = 1; ; $attempt++) {
            $id = ($this->newId)();
            if (!self::validId($id)) {
                throw new QuarantineException('kimlik üreteci geçersiz kimlik döndürdü', QuarantineException::INVALID_ID);
            }
            $shard = $this->shard($dir, $id);
            $path = "$shard/$id";
            // PHP'nin "x" kipi yolu kendi içinde çözer: sarkan bir sembolik bağlantının gösterdiği yere dosya
            // açar. Bu yüzden önce yolda hiçbir şey (bağlantı dahil) olmadığına bakılır, açtıktan sonra da
            // açılan dosyanın gerçekten bu yoldaki normal dosya olduğu doğrulanır.
            clearstatcache(true, $path);
            $out = is_link($path) || file_exists($path) ? false : @fopen($path, 'xb');
            if ($out !== false) {
                $this->assertOpenedHere($out, $path);
                break;
            }
            if ($attempt >= self::ATTEMPTS) {
                throw new QuarantineException('karantinada dosya oluşturulamadı (ad çakışması ya da izin)', QuarantineException::WRITE_FAILED);
            }
        }

        try {
            // İzin içerikten önce: dosya hiçbir an umask'in verdiği izinle dolu durmaz.
            if (!@chmod($path, $this->config->fileMode)) {
                throw new QuarantineException('dosya izni ayarlanamadı', QuarantineException::WRITE_FAILED);
            }
            [$size, $hash] = $this->copy($stream, $out);
            if (!fflush($out) || (function_exists('fsync') && !@fsync($out))) {
                throw new QuarantineException('dosya diske yazılamadı', QuarantineException::WRITE_FAILED);
            }
            fclose($out);
            $out = null;
            clearstatcache(true, $path);
            $perms = @fileperms($path);
            if ($perms === false || ($perms & 0111) !== 0 || ($perms & 0777) !== $this->config->fileMode) {
                throw new QuarantineException(sprintf('dosya izni beklenen gibi değil (%04o)', $perms === false ? 0 : $perms & 0777), QuarantineException::WRITE_FAILED);
            }
        } catch (\Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($path);
            throw $e;
        }

        return new QuarantinedFile($id, $path, $size, $hash, ClientName::clean($clientName), new \DateTimeImmutable());
    }

    /**
     * Karantinadaki dosyanın içeriğini değiştirir: yeni içerik yeni bir kimlikle (storeStream'in bütün
     * denetimleriyle) yazılır, sonra eski dosya silinir. İstemci adı korunur.
     *
     * @throws QuarantineException
     */
    public function replace(QuarantinedFile $old, string $bytes): QuarantinedFile
    {
        $in = fopen('php://memory', 'w+b');
        if ($in === false) {
            throw new QuarantineException('bellek akışı açılamadı', QuarantineException::WRITE_FAILED);
        }
        try {
            fwrite($in, $bytes);
            rewind($in);
            $new = $this->storeStream($in, $old->clientName);
        } finally {
            fclose($in);
        }
        $this->remove($old->id);
        return $new;
    }

    /** Kimliğin karantinadaki yolu. Dosyanın var olup olmadığına bakmaz. @throws QuarantineException */
    public function path(string $id): string
    {
        if (!self::validId($id)) {
            throw new QuarantineException('geçersiz karantina kimliği', QuarantineException::INVALID_ID);
        }
        return $this->config->quarantineDir . '/' . substr($id, 0, 2) . '/' . $id;
    }

    public function exists(string $id): bool
    {
        return self::validId($id) && is_file($this->path($id)) && !is_link($this->path($id));
    }

    /** Karantinadaki dosyayı siler; yoksa false. @throws QuarantineException */
    public function remove(string $id): bool
    {
        $path = $this->path($id);
        return is_file($path) && !is_link($path) && @unlink($path);
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/D', $id);
    }

    /**
     * Açılan tanıtıcı ile yoldaki girdi aynı normal dosya mı? Değilse (araya bir bağlantı girmiş) hiçbir şey
     * yazmadan vazgeçer; bağlantı üzerinden yeni yaratılmış boş hedefi de siler.
     *
     * @param resource $out
     * @throws QuarantineException
     */
    private function assertOpenedHere($out, string $path): void
    {
        $opened = fstat($out);
        clearstatcache(true, $path);
        $entry = @lstat($path);
        $same = $opened !== false && $entry !== false
            && ($entry['mode'] & 0170000) === 0100000
            && $entry['ino'] === $opened['ino'] && $entry['dev'] === $opened['dev'];
        if ($same) {
            return;
        }
        fclose($out);
        $target = @realpath($path);
        if ($target !== false && $opened !== false && ($t = @stat($target)) !== false
            && $t['ino'] === $opened['ino'] && $t['dev'] === $opened['dev'] && $t['size'] === 0) {
            @unlink($target);
        }
        throw new QuarantineException('karantina yolunda beklenmeyen bir girdi var (sembolik bağlantı?)', QuarantineException::UNSAFE_DIRECTORY);
    }

    /** @return array{0: int, 1: string} boyut ve SHA-256 */
    private function copy($in, $out): array
    {
        $max = $this->config->maxFileSize;
        $ctx = hash_init('sha256');
        $size = 0;
        while (!feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false) {
                throw new QuarantineException('kaynak okunurken hata', QuarantineException::READ_FAILED);
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($in);
                if ($meta['timed_out'] ?? false) {
                    throw new QuarantineException('kaynak okunurken zaman aşımı', QuarantineException::READ_FAILED);
                }
                continue;
            }
            $size += strlen($chunk);
            if ($size > $max) {
                throw new QuarantineException(sprintf('dosya sınırı aşıldı (en çok %s)', Bytes::format($max)), QuarantineException::TOO_LARGE);
            }
            hash_update($ctx, $chunk);
            for ($written = 0, $len = strlen($chunk); $written < $len; $written += $n) {
                $n = @fwrite($out, substr($chunk, $written));
                if ($n === false || $n === 0) {
                    throw new QuarantineException('karantinaya yazılamadı (disk dolu olabilir)', QuarantineException::WRITE_FAILED);
                }
            }
        }
        return [$size, hash_final($ctx)];
    }

    /**
     * Karantina dizinini hazırlar ve her yazmadan önce yeniden denetler.
     *
     * @throws QuarantineException
     */
    private function directory(): string
    {
        $dir = $this->config->quarantineDir;
        if (!is_dir($dir) && !$this->makeDir($dir)) {
            throw new QuarantineException("karantina dizini oluşturulamadı: $dir", QuarantineException::UNSAFE_DIRECTORY);
        }
        $real = realpath($dir);
        if ($real === false || str_replace('\\', '/', $real) !== $dir || is_link($dir)) {
            throw new QuarantineException('karantina dizini yapılandırmadakiyle aynı yer değil (sembolik bağlantıyla değiştirilmiş olabilir)', QuarantineException::UNSAFE_DIRECTORY);
        }
        $root = $this->config->documentRoot === null ? false : realpath($this->config->documentRoot);
        if ($root !== false) {
            $root = rtrim(str_replace('\\', '/', $root), '/');
            if ($real === $root || str_starts_with($real . '/', $root . '/')) {
                throw new QuarantineException('karantina dizini web kökünün içinde', QuarantineException::UNSAFE_DIRECTORY);
            }
        }
        $this->assertNotWorldWritable($dir);
        return $dir;
    }

    /** Kimliğin ilk iki karakteriyle adlanan alt dizin. @throws QuarantineException */
    private function shard(string $dir, string $id): string
    {
        $shard = $dir . '/' . substr($id, 0, 2);
        if (is_link($shard)) {
            throw new QuarantineException('karantina alt dizini sembolik bağlantı', QuarantineException::UNSAFE_DIRECTORY);
        }
        if (!is_dir($shard) && !$this->makeDir($shard)) {
            throw new QuarantineException('karantina alt dizini oluşturulamadı', QuarantineException::UNSAFE_DIRECTORY);
        }
        $this->assertNotWorldWritable($shard);
        return $shard;
    }

    private function makeDir(string $dir): bool
    {
        if (!@mkdir($dir, $this->config->dirMode, true) && !is_dir($dir)) {
            return false;
        }
        // mkdir umask'e tabidir; istenen izni açıkça ver (yalnız bizim oluşturduğumuz son dizin için).
        return @chmod($dir, $this->config->dirMode);
    }

    private function assertNotWorldWritable(string $dir): void
    {
        clearstatcache(true, $dir);
        $perms = @fileperms($dir);
        if ($perms === false || ($perms & 0002)) {
            throw new QuarantineException('karantina dizinine herkes yazabiliyor; izinleri daralt (örneğin 0750)', QuarantineException::UNSAFE_DIRECTORY);
        }
    }
}
