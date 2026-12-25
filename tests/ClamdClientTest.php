<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Log\MemoryLogger;
use Aktar\Pipeline\Pipeline;
use Aktar\Pipeline\VirusStage;
use Aktar\Reasons;
use Aktar\Scan\ClamdClient;
use Aktar\Scan\ClamdException;
use Aktar\Upload\Entry;
use PHPUnit\Framework\TestCase;

/**
 * clamd istemcisi ve virüs aşaması, sahte bir clamd'ye karşı (tests/araclar/sahte-clamd.php).
 * Gerçek clamd gerekmez; sahte sunucu zaman aşımı, kopan bağlantı, bozuk yanıt ve akış sınırını da dener.
 */
final class ClamdClientTest extends TestCase
{
    /** @var list<array{0: resource, 1: string}> */
    private array $sunucular = [];
    private string $dizin = '';

    /** EICAR test dizesi; depoda düz durmasın diye çalışırken kurulur (antivirüsler dosyayı işaretlemesin). */
    public static function eicar(): string
    {
        return base64_decode('WDVPIVAlQEFQWzRcUFpYNTQoUF4pN0NDKTd9JEVJQ0FSLVNUQU5EQVJELUFOVElWSVJVUy1URVNULUZJTEUhJEgrSCo=');
    }

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('sahte clamd için unix soketi ve proc_open gerekir');
        }
        $this->dizin = sys_get_temp_dir() . '/aktar-clamd-' . bin2hex(random_bytes(4));
        mkdir($this->dizin, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->sunucular as [$p]) {
            proc_terminate($p);
            proc_close($p);
        }
        $this->sunucular = [];
        if ($this->dizin !== '' && is_dir($this->dizin)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dizin, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->dizin);
        }
    }

    /** Sahte clamd'yi başlatır, adresini döner. */
    private function sahte(string $kip = 'dogru', int $sinir = 1 << 20): string
    {
        $sock = "$this->dizin/" . $kip . count($this->sunucular) . '.sock';
        $p = proc_open([PHP_BINARY, __DIR__ . '/araclar/sahte-clamd.php', $sock, $kip, (string) $sinir], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($p);
        $this->sunucular[] = [$p, $sock];
        self::assertSame("hazır\n", fgets($pipes[1]), 'sahte clamd başlamadı');
        return "unix://$sock";
    }

    public function testPingVersionAndCleanScan(): void
    {
        $c = new ClamdClient($this->sahte(), 2);
        self::assertTrue($c->ping());
        self::assertSame('ClamAV 9.9.9/1/Sahte', $c->version());
        $r = $c->scanString('merhaba dünya');
        self::assertFalse($r->infected);
        self::assertNull($r->signature);
        self::assertSame(strlen('merhaba dünya'), $r->bytes);
    }

    public function testFindsEicarAcrossChunkBoundaries(): void
    {
        // EICAR iki parçanın sınırına denk gelsin: istemci parçalarken içerik bozulmamalı
        $c = new ClamdClient($this->sahte(), 2, 1024);
        $veri = str_repeat('a', 1024 - 30) . self::eicar() . str_repeat('b', 5000);
        $r = $c->scanString($veri);
        self::assertTrue($r->infected);
        self::assertSame('Eicar-Test-Signature', $r->signature);
        self::assertSame(strlen($veri), $r->bytes);

        $dosya = "$this->dizin/ornek.bin";
        file_put_contents($dosya, random_bytes(200_000) . 'ZARARLI-ORNEK');
        self::assertSame('Aktar.Test.Ornek-1', $c->scanFile($dosya)->signature);
        self::assertFalse($c->scanString('')->infected, 'boş akış da taranır');
    }

    public function testFailuresAreTypedNeverClean(): void
    {
        $durumlar = [
            'kapalı soket' => [fn () => "unix://$this->dizin/yok.sock", ClamdException::UNAVAILABLE],
            'yavaş' => [fn () => $this->sahte('yavas'), ClamdException::TIMEOUT],
            'kopuk' => [fn () => $this->sahte('kopuk'), ClamdException::PROTOCOL],
            'bozuk yanıt' => [fn () => $this->sahte('bozuk'), ClamdException::PROTOCOL],
            'clamd hatası' => [fn () => $this->sahte('hata'), ClamdException::ERROR],
            'akış sınırı' => [fn () => $this->sahte('dogru', 10_000), ClamdException::SIZE_LIMIT],
        ];
        foreach ($durumlar as $ad => [$adres, $tur]) {
            $c = new ClamdClient($adres(), 0.5, 4096);
            $t = microtime(true);
            try {
                $c->scanString(str_repeat('x', 50_000));
                self::fail("$ad: istisna bekleniyordu");
            } catch (ClamdException $e) {
                self::assertSame($tur, $e->kind, "$ad: {$e->getMessage()}");
            }
            self::assertLessThan(3, microtime(true) - $t, "$ad: zaman aşımına uyulmalı");
            if ($ad !== 'akış sınırı') {
                self::assertFalse($c->ping(), "$ad: ping hata atmaz, false döner");
            }
        }
    }

    public function testSignatureNameIsSanitized(): void
    {
        $r = (new ClamdClient($this->sahte('tuhaf'), 2))->scanString('x');
        self::assertTrue($r->infected);
        self::assertSame('Ktbimza/b31m', $r->signature, 'denetim karakteri, HTML ve boşluk atılır');
        self::assertSame('adsız imza', ClamdClient::parseScan('stream: <>  FOUND', 1)->signature);
    }

    public function testAddressAndOptionsAreValidated(): void
    {
        foreach ([['/var/run/clamd.ctl'], ['http://127.0.0.1:3310'], ['tcp://127.0.0.1'], ['unix://'], ['unix:///x', 0.0], ['unix:///x', INF], ['unix:///x', 1.0, 10]] as $args) {
            try {
                new ClamdClient(...$args);
                self::fail(json_encode($args) . ' reddedilmeliydi');
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('tcp://clamav:3310', (new ClamdClient('tcp://clamav:3310'))->address);
    }

    private function hat(string|VirusStage $adres): array
    {
        $kok = "$this->dizin/kok";
        @mkdir("$kok/karantina", 0700, true);
        @mkdir("$kok/hedef", 0700, true);
        $config = Config::fromArray(['quarantine_dir' => "$kok/karantina", 'destination_dir' => "$kok/hedef", 'allowed_extensions' => ['txt', 'pdf', 'png']]);
        $asama = $adres instanceof VirusStage ? $adres : new VirusStage(new ClamdClient($adres, 1));
        return [(new Pipeline($config))->withStage($asama), "$kok/karantina"];
    }

    private function giris(string $ad, string $icerik): Entry
    {
        $yol = "$this->dizin/giris-" . bin2hex(random_bytes(3));
        file_put_contents($yol, $icerik);
        return new Entry($ad, $yol, strlen($icerik), UPLOAD_ERR_OK, uploaded: false);
    }

    public function testVirusStageInPipeline(): void
    {
        [$hat, $karantina] = $this->hat($this->sahte());
        $rapor = $hat->process([
            $this->giris('temiz.txt', "Temiz bir not.\n"),
            $this->giris('eicar.txt', self::eicar()),
        ]);
        [$temiz, $kirli] = $rapor->results;
        self::assertTrue($temiz->isAccepted(), json_encode($temiz->toArray()));
        self::assertSame('ClamAV ile tarandı, temiz.', $temiz->notes['virüs'] ?? null);
        self::assertFalse($kirli->isAccepted());
        self::assertSame(RejectedException::MALWARE, $kirli->reason);
        self::assertStringContainsString('Eicar-Test-Signature', $kirli->message);
        self::assertSame('virüs', $kirli->stage);
        self::assertSame(422, Reasons::http(RejectedException::MALWARE));
        self::assertFalse(Reasons::describe(RejectedException::MALWARE)['fix']);
        // reddedilen dosya karantinada kalmaz
        $kalan = array_filter(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($karantina, \FilesystemIterator::SKIP_DOTS))), fn ($f) => $f->isFile());
        self::assertCount(1, $kalan, 'yalnız temiz dosya karantinada');
    }

    public function testScannerDownMeansNotAccepted(): void
    {
        [$hat] = $this->hat("unix://$this->dizin/yok.sock");
        $r = $hat->process([$this->giris('not.txt', 'merhaba')])->results[0];
        self::assertFalse($r->isAccepted(), 'tarayıcı yoksa dosya alınmaz (kapalı başarısızlık)');
        self::assertSame(RejectedException::SERVER_ERROR, $r->reason);
        self::assertStringContainsString('ClamdException', (string) $r->detail, 'ayrıntı günlük için');
        self::assertStringContainsString("bağlanılamadı", (string) $r->detail);
        self::assertSame('virüs', $r->stage);
    }

    public function testSkipModeAcceptsUnscannedAndLogsWithoutTellingTheClient(): void
    {
        $gunluk = new MemoryLogger();
        $asama = new VirusStage(new ClamdClient("unix://$this->dizin/yok.sock", 1), VirusStage::SKIP, logger: $gunluk);
        [$hat] = $this->hat($asama);
        $rapor = $hat->process([$this->giris('a.txt', 'bir'), $this->giris('b.txt', 'iki')]);
        foreach ($rapor->results as $r) {
            self::assertTrue($r->isAccepted(), json_encode($r->toArray()));
            self::assertArrayNotHasKey('virüs', $r->notes, 'taranmadığı istemciye söylenmez');
            self::assertStringNotContainsString('tara', json_encode($r->toArray(), JSON_UNESCAPED_UNICODE));
        }
        self::assertSame(2, $asama->skipped());
        $atlanan = array_values(array_filter($gunluk->events, fn ($e) => $e->name === 'scan.skipped'));
        self::assertCount(2, $atlanan, 'her dosya kimliğiyle günlüğe yazılır');
        self::assertSame($rapor->results[0]->file->id, $atlanan[0]->fields['id']);
        self::assertSame('warning', $atlanan[0]->level);
    }

    public function testCircuitBreakerSkipsReconnectUntilRetryWindowEnds(): void
    {
        $sock = "$this->dizin/gec.sock";
        $kapali = new VirusStage(new ClamdClient("unix://$sock", 1), VirusStage::SKIP, retryAfter: 60);
        $acilir = new VirusStage(new ClamdClient("unix://$sock", 1), VirusStage::SKIP, retryAfter: 0);
        [$hat1] = $this->hat($kapali);
        [$hat2] = $this->hat($acilir);
        $hat1->process([$this->giris('a.txt', 'merhaba dünya')]);
        $hat2->process([$this->giris('a.txt', 'merhaba dünya')]);

        // Tarayıcı açıldı: yeniden deneme penceresindeki aşama hâlâ atlar, penceresi bitmiş olan tarar.
        $p = proc_open([PHP_BINARY, __DIR__ . '/araclar/sahte-clamd.php', $sock, 'dogru'], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        $this->sunucular[] = [$p, $sock];
        self::assertSame("hazır\n", fgets($pipes[1]));
        $r1 = $hat1->process([$this->giris('e.txt', self::eicar())])->results[0];
        $r2 = $hat2->process([$this->giris('e.txt', self::eicar())])->results[0];
        self::assertTrue($r1->isAccepted(), 'pencere içinde bağlanmayı denemez: ' . json_encode($r1->toArray(), JSON_UNESCAPED_UNICODE) . $r1->detail);
        self::assertSame(2, $kapali->skipped());
        self::assertSame(RejectedException::MALWARE, $r2->reason, 'pencere bitince yeniden tarar');
    }

    public function testOnlyConnectionFailuresAreSkippable(): void
    {
        foreach (['yavas' => 'timeout', 'bozuk' => 'protocol', 'hata' => 'error'] as $kip => $tur) {
            $gunluk = new MemoryLogger();
            [$hat] = $this->hat(new VirusStage(new ClamdClient($this->sahte($kip), 0.5), VirusStage::SKIP, logger: $gunluk));
            $r = $hat->process([$this->giris('a.txt', 'merhaba dünya')])->results[0];
            self::assertFalse($r->isAccepted(), "$kip: atlanmaz, yoksa tarayıcıyı yoran dosya taramadan geçer");
            self::assertSame(RejectedException::SERVER_ERROR, $r->reason);
            self::assertStringContainsString('ClamdException', (string) $r->detail, $tur);
            self::assertSame([], array_filter($gunluk->events, fn ($e) => $e->name === 'scan.skipped'));
        }
    }

    public function testFilesBeyondTheScanLimitAreRejectedNotSkipped(): void
    {
        // Yerel sınır: tarayıcıya hiç gidilmez, tarayıcı yoksa bile server_error değil scan_too_large.
        [$hat] = $this->hat(new VirusStage(null, VirusStage::SKIP, maxBytes: 1000));
        $r = $hat->process([$this->giris('b.txt', str_repeat('x', 1001))])->results[0];
        self::assertSame(RejectedException::SCAN_TOO_LARGE, $r->reason);
        self::assertStringContainsString('1000 B', (string) $r->message . (string) $r->detail);
        self::assertSame(413, Reasons::http(RejectedException::SCAN_TOO_LARGE));
        self::assertTrue(Reasons::describe(RejectedException::SCAN_TOO_LARGE)['fix']);

        // clamd'nin kendi sınırı (StreamMaxLength) daha küçükse onun yanıtı da aynı nedene çevrilir.
        [$hat] = $this->hat(new VirusStage(new ClamdClient($this->sahte('dogru', 10_000), 2, 4096), VirusStage::SKIP));
        $r = $hat->process([$this->giris('b.txt', str_repeat('x', 50_000))])->results[0];
        self::assertSame(RejectedException::SCAN_TOO_LARGE, $r->reason);
    }

    public function testDetectFindsTheFirstAnsweringSocket(): void
    {
        $canli = $this->sahte();
        $a = VirusStage::detect(VirusStage::REJECT, 2, ["unix://$this->dizin/yok.sock", $canli]);
        self::assertSame($canli, $a->address());

        $gunluk = new MemoryLogger();
        $yok = VirusStage::detect(VirusStage::SKIP, 2, ["unix://$this->dizin/yok.sock", 'tcp://127.0.0.1:9'], logger: $gunluk);
        self::assertNull($yok->address());
        self::assertSame('scan.unavailable', $gunluk->events[0]->name);
        [$hat] = $this->hat($yok);
        self::assertTrue($hat->process([$this->giris('a.txt', 'merhaba dünya')])->results[0]->isAccepted());
        self::assertSame(1, $yok->skipped());

        [$hat] = $this->hat(VirusStage::detect(VirusStage::REJECT, 2, ["unix://$this->dizin/yok.sock"]));
        self::assertSame(RejectedException::SERVER_ERROR, $hat->process([$this->giris('a.txt', 'merhaba dünya')])->results[0]->reason, 'öntanımlı: tarayıcı yoksa alınmaz');

        foreach ([fn () => new VirusStage(null, 'belki'), fn () => new VirusStage(null, maxBytes: 0), fn () => new VirusStage(null, retryAfter: -1)] as $kur) {
            try {
                $kur();
                self::fail('geçersiz ayar kabul edildi');
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
