<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Pipeline\Inspection;
use Aktar\Pipeline\Pipeline;
use Aktar\Pipeline\Stage;
use Aktar\Reasons;
use Aktar\Upload\Entry;
use Aktar\Upload\UploadedFiles;
use PHPUnit\Framework\TestCase;

final class PipelineTest extends TestCase
{
    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-hat-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www', 'gelen'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->root = (string) realpath($this->root);
        $this->config = Config::fromArray([
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'allowed_extensions' => ['jpg', 'png', 'txt', 'log'],
            'max_file_size' => '2K',
            'max_files' => 4,
        ]);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    private function entry(string $name, string $content, int $error = UPLOAD_ERR_OK): Entry
    {
        $path = "$this->root/gelen/" . bin2hex(random_bytes(6));
        file_put_contents($path, $content);
        return new Entry($name, $path, strlen($content), $error, uploaded: false);
    }

    private function quarantined(): int
    {
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->root/karantina", \FilesystemIterator::SKIP_DOTS)) as $f) {
            $n += $f->isFile() ? 1 : 0;
        }
        return $n;
    }

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

    public function testHerDosyaKendiSonucunuAlirReddedilenKarantinadaKalmaz(): void
    {
        $report = (new Pipeline($this->config))->process([
            $this->entry('tatil.jpg', self::JPEG),
            $this->entry('resim.jpg', "<?php system(\$_GET['c']);"),
            $this->entry('bos.txt', ''),
            $this->entry('buyuk.txt', str_repeat('a', 3000)),
        ]);

        self::assertSame('partial', $report->status());
        self::assertSame(200, $report->httpStatus());
        $byName = [];
        foreach ($report->results as $r) {
            $byName[$r->clientName] = $r;
        }
        self::assertTrue($byName['tatil.jpg']->isAccepted());
        self::assertSame('image/jpeg', $byName['tatil.jpg']->type);
        self::assertSame([RejectedException::SIGNATURE_EXECUTABLE, 'imza'], [$byName['resim.jpg']->reason, $byName['resim.jpg']->stage]);
        self::assertSame([RejectedException::EMPTY_FILE, 'boyut'], [$byName['bos.txt']->reason, $byName['bos.txt']->stage]);
        self::assertSame([RejectedException::TOO_LARGE, 'boyut'], [$byName['buyuk.txt']->reason, $byName['buyuk.txt']->stage]);
        self::assertSame(1, $this->quarantined(), 'yalnız kabul edilen karantinada kalır');
        self::assertFileExists($byName['tatil.jpg']->file->path);
    }

    public function testAdDenetimiKarantinadanOnceGelir(): void
    {
        $report = (new Pipeline($this->config))->process([
            $this->entry('uzantisiz', 'x'),
            $this->entry('kabuk.php', '<?php'),
            $this->entry('fatura.pdf.php', '<?php'),
        ]);
        self::assertSame(['ad', 'ad', 'ad'], array_map(static fn ($r) => $r->stage, $report->results));
        self::assertSame(
            [RejectedException::EXTENSION_MISSING, RejectedException::EXTENSION_NOT_ALLOWED, RejectedException::EXTENSION_NOT_ALLOWED],
            array_map(static fn ($r) => $r->reason, $report->results),
        );
        self::assertSame(0, $this->quarantined());
        self::assertSame('rejected', $report->status());
        self::assertSame(415, $report->httpStatus());
    }

    public function testYuklemeHatasiIlkAsamadaYakalanir(): void
    {
        $r = (new Pipeline($this->config))->process([$this->entry('yarim.txt', 'ab', UPLOAD_ERR_PARTIAL)])->results[0];
        self::assertSame([RejectedException::PARTIAL, 'yükleme'], [$r->reason, $r->stage]);
    }

    public function testIstekDuzeyindeRet(): void
    {
        $p = new Pipeline($this->config);
        $five = array_map(fn (int $i): Entry => $this->entry("$i.txt", 'a'), range(1, 5));
        $report = $p->process($five);
        self::assertSame(RejectedException::TOO_MANY, $report->batchReason);
        self::assertSame(413, $report->httpStatus());
        self::assertSame([], $report->results);
        self::assertSame(0, $this->quarantined());

        $empty = $p->process([]);
        self::assertSame([RejectedException::NO_FILE, 400], [$empty->batchReason, $empty->httpStatus()]);
        self::assertSame('Dosya seçilmedi', $empty->toArray()['title']);
    }

    public function testFormIstegi(): void
    {
        $p = new Pipeline($this->config);
        $over = $p->handleRequest('dosya', [], ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => '9000000'], [], ['post_max_size' => '8M']);
        self::assertSame(RejectedException::TOTAL_TOO_LARGE, $over->batchReason);
        self::assertStringContainsString('post_max_size', (string) $over->batchDetail);

        $none = $p->handleRequest('dosya', ['baska' => []], ['REQUEST_METHOD' => 'POST'], ['a' => '1']);
        self::assertSame(RejectedException::NO_FILE, $none->batchReason);

        // $_FILES'tan gelen yol is_uploaded_file'dan geçmez: karantina sunucu hatası sayar, dosya alınmaz
        $path = "$this->root/gelen/sahte";
        file_put_contents($path, 'merhaba');
        $fake = $p->handleRequest('dosya', ['dosya' => ['name' => 'a.txt', 'tmp_name' => $path, 'size' => 7, 'error' => 0]], ['REQUEST_METHOD' => 'POST'], []);
        self::assertSame([RejectedException::SERVER_ERROR, 'karantina'], [$fake->results[0]->reason, $fake->results[0]->stage]);
        self::assertStringContainsString('is_uploaded_file', (string) $fake->results[0]->detail);
    }

    public function testEklenenAsamaReddedebilirNotDusebilir(): void
    {
        $virus = new class () implements Stage {
            public function name(): string
            {
                return 'virüs';
            }

            public function inspect(Inspection $i): void
            {
                if (str_contains((string) file_get_contents($i->file->path), 'EICAR')) {
                    throw new RejectedException('virus', 'Dosyada zararlı yazılım bulundu.', $i->file->clientName, 'imza: Eicar-Test-Signature');
                }
                $i->notes[$this->name()] = 'temiz';
            }
        };
        $base = new Pipeline($this->config);
        $p = $base->withStage($virus);
        self::assertSame(['yükleme', 'ad', 'boyut', 'karantina', 'imza'], $base->stageNames(), 'özgün hat değişmez');
        self::assertSame(['yükleme', 'ad', 'boyut', 'karantina', 'imza', 'virüs'], $p->stageNames());

        $report = $p->process([$this->entry('not.txt', 'merhaba'), $this->entry('eicar.txt', 'X5O EICAR test')]);
        [$ok, $bad] = $report->results;
        self::assertSame(['virüs' => 'temiz'], $ok->notes);
        self::assertSame(['virus', 'virüs'], [$bad->reason, $bad->stage]);
        self::assertSame('Dosya alınmadı', $bad->toArray()['title'], 'katalogda olmayan neden için genel başlık');
        self::assertSame(1, $this->quarantined());
    }

    public function testBeklenmedikHataKullaniciyaAyrintiGostermez(): void
    {
        $broken = new class () implements Stage {
            public function name(): string
            {
                return 'bozuk';
            }

            public function inspect(Inspection $i): void
            {
                throw new \RuntimeException('/var/gizli/yol okunamadı');
            }
        };
        $report = (new Pipeline($this->config))->withStage($broken)->process([$this->entry('a.txt', 'merhaba')]);
        $r = $report->results[0];
        self::assertSame([RejectedException::SERVER_ERROR, 'bozuk'], [$r->reason, $r->stage]);
        self::assertSame(500, $report->httpStatus());
        $json = json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('/var/gizli', $json);
        self::assertStringNotContainsString($this->root, $json);
        self::assertStringContainsString('RuntimeException: /var/gizli/yol okunamadı', implode("\n", $report->logLines()));
        self::assertSame(0, $this->quarantined());
    }

    public function testYapilandirmaHatasiYutulmazDosyaSilinir(): void
    {
        // .log izinli ama içerik türü bilinmiyor: geliştiricinin $extraTypes ile bildirmesi gerekir.
        try {
            (new Pipeline($this->config))->process([$this->entry('sunucu.log', 'hata yok')]);
            self::fail('ConfigurationException bekleniyordu');
        } catch (ConfigurationException) {
            self::assertSame(0, $this->quarantined());
        }
        $ok = (new Pipeline($this->config, extraTypes: ['log' => ['text/plain']]))->process([$this->entry('sunucu.log', 'hata yok')]);
        self::assertSame('accepted', $ok->status());
    }

    public function testRaporIstemciyeYolVeOzetVermez(): void
    {
        $report = (new Pipeline($this->config))->process([$this->entry("../../etc/a\x01b.jpg", self::JPEG)]);
        $arr = $report->toArray();
        self::assertSame('accepted', $arr['status']);
        $file = $arr['files'][0];
        self::assertSame(['name', 'status', 'id', 'size', 'type'], array_keys($file));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $file['id']);
        self::assertStringNotContainsString('/', $file['name']);
        self::assertStringNotContainsString("\x01", implode("\n", $report->logLines()));
    }

    public function testKullanicininDuzeltebilecegiNedenOnceSoylenir(): void
    {
        $broken = new class () implements Stage {
            public function name(): string
            {
                return 'bozuk';
            }

            public function inspect(Inspection $i): void
            {
                throw new \LogicException('x');
            }
        };
        $report = (new Pipeline($this->config))->withStage($broken)->process([$this->entry('a.txt', 'a'), $this->entry('b.exe', 'MZ')]);
        self::assertSame(415, $report->httpStatus(), 'sunucu hatası 500 yerine düzeltilebilir uzantı hatası');
    }

    public function testFilesAlaniDuzlestirilir(): void
    {
        self::assertCount(1, UploadedFiles::from(['name' => 'a.txt', 'tmp_name' => '/tmp/x', 'size' => 3, 'error' => 0]));
        $multi = UploadedFiles::from([
            'name' => ['a.txt', '', 'c.png'],
            'tmp_name' => ['/tmp/a', '', '/tmp/c'],
            'size' => [1, 0, 3],
            'error' => [0, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_PARTIAL],
        ]);
        self::assertSame(['a.txt', 'c.png'], array_map(static fn (Entry $e) => $e->clientName, $multi), 'boş yuva atılır');
        self::assertSame(UPLOAD_ERR_PARTIAL, $multi[1]->error);
        self::assertTrue($multi[0]->uploaded);

        $nested = UploadedFiles::from([
            'name' => ['on' => ['x.jpg'], 'arka' => ['y.jpg']],
            'tmp_name' => ['on' => ['/tmp/x'], 'arka' => ['/tmp/y']],
            'size' => ['on' => [1], 'arka' => [2]],
            'error' => ['on' => [0], 'arka' => [0]],
        ]);
        self::assertSame(['x.jpg', 'y.jpg'], array_map(static fn (Entry $e) => $e->clientName, $nested));

        self::assertSame([], UploadedFiles::from(['name' => 'a', 'tmp_name' => ['dizi'], 'error' => 0]), 'biçimi bozuk alan');
        self::assertSame([], UploadedFiles::from(['name' => 'a']));
        self::assertSame([], UploadedFiles::from(['name' => '', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE]));
    }

    public function testHerRetNedeniKatalogdaVar(): void
    {
        $codes = array_filter((new \ReflectionClass(RejectedException::class))->getConstants(), 'is_string');
        foreach ($codes as $name => $code) {
            self::assertArrayHasKey($code, Reasons::ALL, "$name kataloğa eklenmeli");
        }
        self::assertSame(count($codes), count(Reasons::ALL), 'katalogda fazladan neden yok');
        foreach (Reasons::ALL as $code => $d) {
            self::assertGreaterThanOrEqual(400, $d['http'], $code);
            self::assertNotSame('', $d['title'], $code);
        }
        self::assertFalse(Reasons::describe(RejectedException::SERVER_ERROR)['fix']);
    }
}
