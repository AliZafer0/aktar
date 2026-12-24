<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Log\Anonymize;
use Aktar\Log\Event;
use Aktar\Log\JsonLinesLogger;
use Aktar\Log\MemoryLogger;
use Aktar\Log\PsrBridge;
use Aktar\Pipeline\Pipeline;
use Aktar\Upload\Entry;
use PHPUnit\Framework\TestCase;

final class LogTest extends TestCase
{
    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-gunluk-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www', 'gelen', 'log'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->root = (string) realpath($this->root);
        $this->config = Config::fromArray([
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'allowed_extensions' => ['jpg', 'txt'],
            'max_file_size' => '2K',
            'max_files' => 3,
        ]);
    }

    protected function tearDown(): void
    {
        @chmod("$this->root/log", 0750);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    private function entry(string $name, string $content): Entry
    {
        $path = "$this->root/gelen/" . bin2hex(random_bytes(6));
        file_put_contents($path, $content);
        return new Entry($name, $path, strlen($content), UPLOAD_ERR_OK, uploaded: false);
    }

    /** @return list<array<string, mixed>> */
    private static function lines(string $path): array
    {
        return array_map(static fn (string $l): array => json_decode($l, true, 512, JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES));
    }

    public function testHatOlaylariAyniIstekKimligiyleYazilir(): void
    {
        $log = new MemoryLogger();
        $report = (new Pipeline($this->config))->withLogger($log)->handleRequest('dosya', [], ['REMOTE_ADDR' => '203.0.113.77', 'REQUEST_METHOD' => 'POST'], []);
        self::assertSame('request.rejected', $log->events[0]->name);
        self::assertSame(['request' => $report->requestId, 'ip' => '203.0.113.0', 'reason' => 'no_file'], array_diff_key($log->events[0]->toArray(), ['time' => 0, 'level' => 0, 'event' => 0]));
        self::assertSame($report->requestId, $report->toArray()['request']);

        $log = new MemoryLogger();
        $report = (new Pipeline($this->config))->withLogger($log)->process([
            $this->entry('not.txt', 'merhaba'),
            $this->entry('resim.jpg', '<?php echo 1;'),
        ], context: ['user' => 42]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $report->requestId);
        [$ok, $bad] = array_map(static fn (Event $e): array => $e->toArray(), $log->events);
        self::assertSame(['file.accepted', 'info', $report->requestId, 42, 'not.txt', 'text/plain', 7], [$ok['event'], $ok['level'], $ok['request'], $ok['user'], $ok['name'], $ok['type'], $ok['size']]);
        self::assertSame(hash('sha256', 'merhaba'), $ok['sha256']);
        self::assertIsFloat($ok['duration_ms']);
        self::assertSame(['file.rejected', 'warning', RejectedException::SIGNATURE_EXECUTABLE, 'imza', 13], [$bad['event'], $bad['level'], $bad['reason'], $bad['stage'], $bad['size']]);
        self::assertArrayNotHasKey('id', $bad, 'reddedilen dosyanın karantina kimliği yok (silindi)');
    }

    public function testSunucuHatasiErrorSeviyesindeIstekReddiUyari(): void
    {
        $log = new MemoryLogger();
        $broken = new class () implements \Aktar\Pipeline\Stage {
            public function name(): string
            {
                return 'bozuk';
            }

            public function inspect(\Aktar\Pipeline\Inspection $i): void
            {
                throw new \RuntimeException('disk okunamadı');
            }
        };
        (new Pipeline($this->config))->withStage($broken)->withLogger($log)->process([$this->entry('a.txt', 'merhaba dünya')]);
        self::assertSame(Event::ERROR, $log->events[0]->level, json_encode($log->events[0]->toArray(), JSON_UNESCAPED_UNICODE));
        self::assertSame('RuntimeException: disk okunamadı', $log->events[0]->fields['detail']);

        $log = new MemoryLogger();
        (new Pipeline($this->config))->withLogger($log)->process(array_map(fn (int $i): Entry => $this->entry("$i.txt", 'a'), range(1, 4)));
        $e = $log->named('request.rejected')[0]->toArray();
        self::assertSame([Event::WARNING, RejectedException::TOO_MANY, 4, 4], [$e['level'], $e['reason'], $e['files'], $e['total_size']]);
    }

    public function testJsonSatirlariEnjeksiyonaKapali(): void
    {
        $path = "$this->root/log/aktar.jsonl";
        $logger = new JsonLinesLogger($path, config: $this->config);
        $logger->log(new Event('file.rejected', Event::WARNING, ['name' => "a\n{\"event\":\"sahte\"}\r\x07.jpg", 'detail' => "bozuk \xC3\x28 utf8"]));
        $logger->log(new Event('file.accepted', Event::INFO, ['name' => 'çiçek/ğüş.txt', 'size' => 3, 'duration_ms' => 1.0]));
        $raw = (string) file_get_contents($path);
        self::assertSame(2, substr_count($raw, "\n"), 'her olay tek satır');
        [$a, $b] = self::lines($path);
        self::assertSame("a\n{\"event\":\"sahte\"}\r\x07.jpg", $a['name'], 'ad bozulmadan geri okunur');
        self::assertSame('file.rejected', $a['event']);
        self::assertSame("bozuk \u{FFFD}( utf8", $a['detail'], 'geçersiz UTF-8 yerine U+FFFD');
        self::assertStringContainsString('"name":"çiçek/ğüş.txt"', $raw, 'Türkçe ve eğik çizgi kaçırılmadan');
        self::assertStringContainsString('"duration_ms":1.0', $raw);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}\+00:00$/', $b['time']);
        self::assertSame(['time', 'level', 'event', 'name', 'size', 'duration_ms'], array_keys($b), 'sıra sabit, boş alan yok');
        self::assertSame(0640, fileperms($path) & 0777);
        self::assertNull($logger->lastError());
    }

    public function testBoyutAsilincaDondurulurEnEskisiSilinir(): void
    {
        $path = "$this->root/log/aktar.jsonl";
        $logger = new JsonLinesLogger($path, maxBytes: 1024, keep: 2);
        for ($i = 0; $i < 40; $i++) {
            $logger->log(new Event('file.accepted', Event::INFO, ['n' => $i, 'pad' => str_repeat('x', 60)]));
        }
        self::assertFileExists("$path.1");
        self::assertFileExists("$path.2");
        self::assertFileDoesNotExist("$path.3");
        foreach ([$path, "$path.1", "$path.2"] as $f) {
            self::assertLessThanOrEqual(1024, filesize($f));
        }
        $last = self::lines($path);
        self::assertSame(39, end($last)['n'], 'en yeni satır güncel dosyada');
        $all = array_merge(self::lines("$path.2"), self::lines("$path.1"), $last);
        $ns = array_column($all, 'n');
        self::assertSame(range($ns[0], 39), $ns, 'döndürmede satır kaybolmaz ve sıra korunur');
    }

    public function testYazilamayanGunlukYuklemeyiBozmaz(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root her dizine yazabilir');
        }
        $logger = new JsonLinesLogger("$this->root/log/aktar.jsonl");
        chmod("$this->root/log", 0500);
        $prev = ini_set('error_log', "$this->root/php-hata.log");
        try {
            $report = (new Pipeline($this->config))->withLogger($logger)->process([$this->entry('a.txt', 'merhaba')]);
        } finally {
            ini_set('error_log', (string) $prev);
        }
        self::assertSame('accepted', $report->status());
        self::assertNotNull($logger->lastError());
        self::assertStringContainsString('[aktar] günlük:', (string) file_get_contents("$this->root/php-hata.log"));
    }

    public function testYanlisKurulumHemenGorunur(): void
    {
        $cases = [
            'göreli' => fn () => new JsonLinesLogger('log/aktar.jsonl'),
            'dizin yok' => fn () => new JsonLinesLogger("$this->root/yok/aktar.jsonl"),
            'web kökü' => fn () => new JsonLinesLogger("$this->root/www/aktar.jsonl", config: $this->config),
            'küçük sınır' => fn () => new JsonLinesLogger("$this->root/log/a.jsonl", maxBytes: 100),
            'saklama' => fn () => new JsonLinesLogger("$this->root/log/a.jsonl", keep: 0),
            'çalıştırılabilir' => fn () => new JsonLinesLogger("$this->root/log/a.jsonl", fileMode: 0750),
            'psr değil' => fn () => new PsrBridge(new \stdClass()),
        ];
        foreach ($cases as $name => $make) {
            try {
                $make();
                self::fail("$name: ConfigurationException bekleniyordu");
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPsrKopru(): void
    {
        $psr = new class () {
            /** @var list<array{mixed, string, array<string, mixed>}> */
            public array $calls = [];

            /** @param array<string, mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->calls[] = [$level, (string) $message, $context];
            }
        };
        (new PsrBridge($psr))->log(new Event('file.rejected', Event::WARNING, ['reason' => 'too_large', 'name' => 'a.jpg']));
        self::assertSame([['warning', 'aktar file.rejected', ['reason' => 'too_large', 'name' => 'a.jpg']]], $psr->calls);
    }

    public function testIpKisaltma(): void
    {
        self::assertSame('203.0.113.0', Anonymize::ip('203.0.113.77'));
        self::assertSame('2001:db8:85a3::', Anonymize::ip('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        self::assertSame('192.0.2.0', Anonymize::ip('::ffff:192.0.2.9'));
        self::assertNull(Anonymize::ip('localhost'));
        self::assertNull(Anonymize::ip(''));
        self::assertNull(Anonymize::ip(null));
    }
}
