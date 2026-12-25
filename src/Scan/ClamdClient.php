<?php

declare(strict_types=1);

namespace Aktar\Scan;

use Aktar\Exception\ConfigurationException;

/**
 * clamd (ClamAV artalan süreci) istemcisi. Dosyayı diske clamd'nin okuyacağı bir yere koymadan, soket
 * üzerinden akış olarak taratır (INSTREAM). Böylece clamd'nin karantina dizinini okuma izni gerekmez ve
 * clamd başka bir makinede de çalışabilir.
 *
 *     $clamd = new ClamdClient('unix:///var/run/clamav/clamd.ctl');
 *     $sonuc = $clamd->scanFile($yol);   // ScanResult; tarama yapılamazsa ClamdException
 *
 * Protokol (clamd(8)): komutlar `z` önekiyle gönderilir ve NUL ile biter; yanıt da NUL ile biter.
 * `zINSTREAM` ardından veri parçaları gelir: her biri 4 baytlık ağ sıralı uzunluk + veri; uzunluğu 0 olan
 * parça akışı bitirir. Yanıt `stream: OK`, `stream: <imza> FOUND` ya da `... ERROR` biçimindedir.
 * Her istek ayrı bağlantıdır (clamd varsayılan olarak bir komuttan sonra bağlantıyı kapatır).
 */
final class ClamdClient
{
    /** Yaygın dağıtımlardaki clamd soketleri ve öntanımlı TCP bağlantı noktası, deneme sırasıyla. */
    public const COMMON_ADDRESSES = [
        'unix:///var/run/clamav/clamd.ctl',   // Debian, Ubuntu
        'unix:///run/clamav/clamd.ctl',
        'unix:///run/clamd.scan/clamd.sock',  // Fedora, RHEL
        'unix:///var/run/clamd.scan/clamd.sock',
        'unix:///tmp/clamd.socket',           // Homebrew, kaynak kurulumu
        'tcp://127.0.0.1:3310',
    ];

    /** clamd'nin öntanımlı StreamMaxLength değeri (25 MB); sunucu daha büyüğünü reddeder. */
    public const DEFAULT_STREAM_MAX = 25 * 1024 * 1024;

    private const MAX_REPLY = 4096;

    /**
     * @param string $address `unix:///yol/clamd.ctl` ya da `tcp://ana-bilgisayar:3310`
     * @param float $timeout bağlanma ve her okuma/yazma için saniye; büyük dosyada tarama süresi de buna girer
     * @param int $chunkSize INSTREAM parça boyu (bayt)
     */
    public function __construct(
        public readonly string $address,
        public readonly float $timeout = 30.0,
        private readonly int $chunkSize = 65536,
    ) {
        if (!preg_match('#^(unix://.+|tcp://[^/\s]+:\d{1,5})$#', $address)) {
            throw new ConfigurationException("clamd adresi \"unix:///yol/clamd.ctl\" ya da \"tcp://ana-bilgisayar:3310\" biçiminde olmalı: $address");
        }
        if (!($timeout > 0) || !is_finite($timeout)) {
            throw new ConfigurationException('clamd zaman aşımı pozitif bir sayı olmalı.');
        }
        if ($chunkSize < 1024 || $chunkSize > 16 * 1024 * 1024) {
            throw new ConfigurationException('clamd parça boyu 1 KB ile 16 MB arasında olmalı.');
        }
    }

    /** clamd yanıt veriyor mu? Hata atmaz. */
    public function ping(): bool
    {
        try {
            return $this->command('zPING') === 'PONG';
        } catch (ClamdException) {
            return false;
        }
    }

    /**
     * Motor ve imza veritabanı sürümü, ör. "ClamAV 1.0.7/27500/Thu Dec 25 09:27:01 2026".
     *
     * @throws ClamdException
     */
    public function version(): string
    {
        return $this->command('zVERSION');
    }

    /** @throws ClamdException */
    public function scanFile(string $path): ScanResult
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            throw new ClamdException(ClamdException::ERROR, "taranacak dosya açılamadı: $path");
        }
        try {
            return $this->scanStream($h);
        } finally {
            fclose($h);
        }
    }

    /** @throws ClamdException */
    public function scanString(string $bytes): ScanResult
    {
        $h = fopen('php://memory', 'w+b');
        fwrite($h, $bytes);
        rewind($h);
        try {
            return $this->scanStream($h);
        } finally {
            fclose($h);
        }
    }

    /**
     * Akışı sonuna kadar okuyup clamd'ye taratır.
     *
     * @param resource $stream
     * @throws ClamdException
     */
    public function scanStream($stream): ScanResult
    {
        $sock = $this->connect();
        $sent = 0;
        try {
            $ok = $this->write($sock, "zINSTREAM\0");
            while ($ok && !feof($stream)) {
                $chunk = fread($stream, $this->chunkSize);
                if ($chunk === false) {
                    throw new ClamdException(ClamdException::ERROR, 'taranacak akış okunamadı');
                }
                if ($chunk === '') {
                    continue;
                }
                $ok = $this->write($sock, pack('N', strlen($chunk)) . $chunk);
                $sent += $ok ? strlen($chunk) : 0;
            }
            if ($ok) {
                $this->write($sock, pack('N', 0));
            }
            // Yazma yarıda kaldıysa clamd büyük olasılıkla sınırı aştığımızı söyleyip bağlantıyı kapattı: yanıtı oku.
            $reply = $this->read($sock);
        } finally {
            fclose($sock);
        }
        return self::parseScan($reply, $sent);
    }

    /** @internal Testler için açık: INSTREAM yanıtını çözer. */
    public static function parseScan(string $reply, int $bytes): ScanResult
    {
        if ($reply === 'stream: OK') {
            return new ScanResult(false, null, $bytes);
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m)) {
            return new ScanResult(true, self::cleanSignature($m[1]), $bytes);
        }
        if (str_contains($reply, 'size limit exceeded')) {
            throw new ClamdException(ClamdException::SIZE_LIMIT, "clamd: $reply");
        }
        if (str_ends_with($reply, 'ERROR')) {
            throw new ClamdException(ClamdException::ERROR, "clamd: $reply");
        }
        throw new ClamdException(ClamdException::PROTOCOL, 'clamd yanıtı anlaşılamadı: ' . substr(self::printable($reply), 0, 120));
    }

    /** İmza adı clamd'den gelir; kullanıcıya gösterilmeden önce yazdırılabilir, kısa bir metne indirgenir. */
    private static function cleanSignature(string $s): string
    {
        $s = (string) preg_replace('/[^A-Za-z0-9._:\/+\-]/', '', $s);
        return $s === '' ? 'adsız imza' : substr($s, 0, 100);
    }

    private static function printable(string $s): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    /** @throws ClamdException */
    private function command(string $cmd): string
    {
        $sock = $this->connect();
        try {
            if (!$this->write($sock, "$cmd\0")) {
                throw new ClamdException(ClamdException::PROTOCOL, "clamd'ye $cmd yazılamadı");
            }
            return $this->read($sock);
        } finally {
            fclose($sock);
        }
    }

    /**
     * @return resource
     * @throws ClamdException
     */
    private function connect()
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($this->address, $errno, $errstr, $this->timeout);
        if ($sock === false) {
            throw new ClamdException(ClamdException::UNAVAILABLE, "clamd'ye bağlanılamadı ($this->address): " . ($errstr !== '' ? $errstr : "hata $errno"));
        }
        $sec = (int) $this->timeout;
        stream_set_timeout($sock, $sec, (int) (($this->timeout - $sec) * 1e6));
        return $sock;
    }

    /**
     * Bütün baytları yazar. Karşı taraf bağlantıyı kapattıysa false (yanıt yine okunabilir).
     *
     * @param resource $sock
     * @throws ClamdException zaman aşımı
     */
    private function write($sock, string $data): bool
    {
        $off = 0;
        $len = strlen($data);
        while ($off < $len) {
            $n = @fwrite($sock, substr($data, $off, 1 << 16));
            if ($n === false || $n === 0) {
                if (stream_get_meta_data($sock)['timed_out']) {
                    throw new ClamdException(ClamdException::TIMEOUT, "clamd'ye yazarken zaman aşımı ({$this->timeout} sn)");
                }
                return false;
            }
            $off += $n;
        }
        return true;
    }

    /**
     * NUL'a kadar okur.
     *
     * @param resource $sock
     * @throws ClamdException
     */
    private function read($sock): string
    {
        $buf = '';
        while (!str_contains($buf, "\0")) {
            $part = fread($sock, 512);
            if ($part === false || $part === '') {
                if (stream_get_meta_data($sock)['timed_out']) {
                    throw new ClamdException(ClamdException::TIMEOUT, "clamd yanıtı gecikti ({$this->timeout} sn)");
                }
                if (feof($sock)) {
                    break;
                }
                continue;
            }
            $buf .= $part;
            if (strlen($buf) > self::MAX_REPLY) {
                throw new ClamdException(ClamdException::PROTOCOL, 'clamd yanıtı beklenenden uzun');
            }
        }
        $reply = rtrim(explode("\0", $buf, 2)[0], "\n");
        if ($reply === '') {
            throw new ClamdException(ClamdException::PROTOCOL, 'clamd yanıt vermeden bağlantıyı kapattı');
        }
        return $reply;
    }
}
