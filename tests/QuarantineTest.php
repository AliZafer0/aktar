<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\AktarException;
use Aktar\Exception\QuarantineException;
use Aktar\Upload\Quarantine;
use PHPUnit\Framework\TestCase;

final class QuarantineTest extends TestCase
{
    private string $root;
    private int $umask;

    protected function setUp(): void
    {
        $this->umask = umask();
        $this->root = sys_get_temp_dir() . '/aktar-kar-' . bin2hex(random_bytes(4));
        mkdir("$this->root/www", 0750, true);
        mkdir("$this->root/dosyalar", 0750);
        $this->root = (string) realpath($this->root);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        self::removeTree($this->root);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @chmod($path, 0600);
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0700);
        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::removeTree("$path/$item");
            }
        }
        rmdir($path);
    }

    /** @param array<string, mixed> $extra */
    private function quarantine(array $extra = [], ?\Closure $ids = null): Quarantine
    {
        $config = Config::fromArray($extra + [
            'quarantine_dir' => "$this->root/veri/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'max_file_size' => '1K',
        ]);
        return new Quarantine($config, $ids);
    }

    private function source(string $content): string
    {
        $path = "$this->root/kaynak-" . bin2hex(random_bytes(3));
        file_put_contents($path, $content);
        return $path;
    }

    public function testRastgeleUzantisizAdlaYazar(): void
    {
        $q = $this->quarantine();
        $f = $q->storeLocal($this->source('merhaba'), 'resim.php.jpg');

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $f->id);
        self::assertSame("$this->root/veri/karantina/" . substr($f->id, 0, 2) . "/$f->id", $f->path);
        self::assertSame('merhaba', file_get_contents($f->path));
        self::assertSame(7, $f->size);
        self::assertSame(hash('sha256', 'merhaba'), $f->sha256);
        self::assertSame('resim.php.jpg', $f->clientName);
        self::assertStringNotContainsString('.', basename($f->path), 'diskteki adda uzantı olmamalı');
        self::assertTrue($q->exists($f->id));
    }

    public function testUmaskSifirkenBileCalistirmaIzniYok(): void
    {
        umask(0);
        $q = $this->quarantine();
        $f = $q->storeLocal($this->source('x'), 'betik.sh');

        self::assertSame(0640, fileperms($f->path) & 0777);
        self::assertSame(0, fileperms($f->path) & 0111);
        self::assertSame(0750, fileperms(dirname($f->path)) & 0777);
        self::assertSame(0750, fileperms("$this->root/veri/karantina") & 0777);
    }

    public function testIstenenDosyaIzniUygulanir(): void
    {
        $f = $this->quarantine(['file_mode' => 0600])->storeLocal($this->source('x'), 'a.txt');
        self::assertSame(0600, fileperms($f->path) & 0777);
    }

    public function testIstemciAdiYolaKarismaz(): void
    {
        $q = $this->quarantine();
        $f = $q->storeLocal($this->source('x'), "../../www/.htaccess");
        self::assertStringStartsWith("$this->root/veri/karantina/", $f->path);
        self::assertSame('htaccess', $f->clientName);
        self::assertFileDoesNotExist("$this->root/www/.htaccess");
        self::assertSame(['.', '..'], scandir("$this->root/www"));
    }

    public function testHerYuklemeAyriKimlikAlir(): void
    {
        $q = $this->quarantine();
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            $ids[] = $q->storeLocal($this->source("$i"), 'a.txt')->id;
        }
        self::assertCount(20, array_unique($ids));
    }

    public function testSinirAsilincaYarimDosyaKalmaz(): void
    {
        $q = $this->quarantine();
        try {
            $q->storeLocal($this->source(str_repeat('a', 1025)), 'buyuk.txt');
            self::fail('sınır aşımı reddedilmeliydi');
        } catch (QuarantineException $e) {
            self::assertSame(QuarantineException::TOO_LARGE, $e->getCode());
            self::assertInstanceOf(AktarException::class, $e);
        }
        $left = glob("$this->root/veri/karantina/*/*") ?: [];
        self::assertSame([], $left);
        // tam sınırda kabul
        self::assertSame(1024, $q->storeLocal($this->source(str_repeat('a', 1024)), 'tam.txt')->size);
    }

    public function testAkistanYazar(): void
    {
        $s = fopen('php://memory', 'w+b');
        fwrite($s, "satır 1\nsatır 2\n");
        rewind($s);
        $f = $this->quarantine()->storeStream($s, 'not.txt');
        self::assertSame("satır 1\nsatır 2\n", file_get_contents($f->path));
    }

    public function testYuklenmemisYolReddedilir(): void
    {
        $this->expectExceptionCode(QuarantineException::NOT_UPLOADED);
        $this->quarantine()->storeUpload('/etc/passwd', 'passwd');
    }

    public function testSembolikBaglantiyaYazmaz(): void
    {
        $id = str_repeat('ab', 16);
        $q = $this->quarantine([], static fn (): string => $id);
        $q->storeLocal($this->source('ilk'), 'a.txt'); // alt dizini oluştur
        $q->remove($id);
        $hedef = "$this->root/www/ele-gecirildi.php";
        symlink($hedef, $q->path($id));

        try {
            $q->storeLocal($this->source('<?php kötü();'), 'a.txt');
            self::fail('var olan bağlantının üzerine yazılmamalıydı');
        } catch (QuarantineException $e) {
            self::assertSame(QuarantineException::WRITE_FAILED, $e->getCode());
        }
        self::assertFileDoesNotExist($hedef);
        self::assertTrue(is_link($q->path($id)), 'bağlantı silinmemeli, yalnız yazılmamalı');
    }

    public function testCakismadaYenidenDener(): void
    {
        $seq = [str_repeat('cd', 16), str_repeat('cd', 16), str_repeat('ef', 16)];
        $q = $this->quarantine([], static function () use (&$seq): string {
            return array_shift($seq);
        });
        $a = $q->storeLocal($this->source('1'), 'a.txt');
        $b = $q->storeLocal($this->source('2'), 'b.txt');
        self::assertSame(str_repeat('cd', 16), $a->id);
        self::assertSame(str_repeat('ef', 16), $b->id);
        self::assertSame('1', file_get_contents($a->path), 'ilk dosya ezilmemeli');
    }

    public function testDizinSonradanBaglantiylaDegistirilirseYazmaz(): void
    {
        $q = $this->quarantine();
        $q->storeLocal($this->source('x'), 'a.txt');
        self::removeTree("$this->root/veri/karantina");
        symlink("$this->root/www", "$this->root/veri/karantina");

        $this->expectExceptionCode(QuarantineException::UNSAFE_DIRECTORY);
        $q->storeLocal($this->source('y'), 'b.txt');
    }

    public function testHerkeseYazilabilirDizinReddedilir(): void
    {
        $q = $this->quarantine();
        $q->storeLocal($this->source('x'), 'a.txt');
        chmod("$this->root/veri/karantina", 0777);

        $this->expectExceptionCode(QuarantineException::UNSAFE_DIRECTORY);
        $q->storeLocal($this->source('y'), 'b.txt');
    }

    public function testGecersizKimlikReddedilir(): void
    {
        $q = $this->quarantine();
        self::assertFalse($q->exists('../../etc/passwd'));
        $this->expectExceptionCode(QuarantineException::INVALID_ID);
        $q->remove('../' . str_repeat('a', 29));
    }

    public function testSilme(): void
    {
        $q = $this->quarantine();
        $f = $q->storeLocal($this->source('x'), 'a.txt');
        self::assertTrue($q->remove($f->id));
        self::assertFalse($q->exists($f->id));
        self::assertFalse($q->remove($f->id));
    }
}
