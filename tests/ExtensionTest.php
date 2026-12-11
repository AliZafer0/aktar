<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\AktarException;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Extension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExtensionTest extends TestCase
{
    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-uz-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->config = Config::fromArray([
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'allowed_extensions' => ['jpg', 'png', 'pdf', 'tar'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            rmdir("$this->root/$dir");
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{string, string}> */
    public static function allowed(): iterable
    {
        yield 'düz' => ['foto.jpg', 'jpg'];
        yield 'büyük harf' => ['FOTO.JPG', 'jpg'];
        yield 'noktalı ad' => ['rapor.2024.v2.pdf', 'pdf'];
        yield 'yol parçası atılır' => ['../../etc/kabuk.png', 'png'];
        yield 'windows yolu' => ['C:\\Users\\ali\\Masaüstü\\özet.pdf', 'pdf'];
        yield 'sondaki nokta ve boşluk' => ['belge.pdf. ', 'pdf'];
        yield 'türkçe ad' => ['Çiğdem ışık.png', 'png'];
        yield 'izinli olmayan iç parça' => ['yedek.gz.tar', 'tar'];
    }

    #[DataProvider('allowed')]
    public function testIzinliUzanti(string $name, string $ext): void
    {
        self::assertSame($ext, Extension::check($this->config, $name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        yield 'uzantısız' => ['README', RejectedException::EXTENSION_MISSING];
        yield 'yalnız nokta' => ['.htaccess', RejectedException::EXTENSION_MISSING];
        yield 'sonda nokta' => ['kabuk.php.', RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'izinsiz' => ['kurulum.exe', RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'takma ad yok' => ['foto.jpeg', RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'tam genişlik harfler' => ['foto.ｊｐｇ', RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'yön değiştirici' => ["fatura\u{202E}gpj.exe", RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'çift uzantı' => ['kabuk.php.jpg', RejectedException::EXTENSION_DOUBLE];
        yield 'çift uzantı büyük harf' => ['kabuk.PhTmL.png', RejectedException::EXTENSION_DOUBLE];
        yield 'boşluklu iç parça' => ['kabuk.php .jpg', RejectedException::EXTENSION_DOUBLE];
        yield 'ADS' => ['kabuk.asp:.jpg', RejectedException::EXTENSION_DOUBLE];
        yield 'NUL baytı' => ["kabuk.php\0.jpg", RejectedException::EXTENSION_DOUBLE];
        yield 'htaccess iç parça' => ['x.htaccess.pdf', RejectedException::EXTENSION_DOUBLE];
    }

    #[DataProvider('rejected')]
    public function testReddedilir(string $name, string $reason): void
    {
        try {
            Extension::check($this->config, $name);
            self::fail("$name kabul edilmemeliydi");
        } catch (RejectedException $e) {
            self::assertSame($reason, $e->reason);
            self::assertInstanceOf(AktarException::class, $e);
            self::assertStringNotContainsString($this->root, $e->getMessage());
            self::assertNotNull($e->clientName);
        }
    }

    public function testMesajIzinliTurleriSoyler(): void
    {
        try {
            Extension::check($this->config, 'kurulum.exe');
            self::fail();
        } catch (RejectedException $e) {
            self::assertSame('“.exe” uzantılı dosyalar alınmıyor. Alınan türler: jpg, pdf, png, tar.', $e->getMessage());
        }
    }

    public function testGaripUzantiMesajaYazilmaz(): void
    {
        try {
            Extension::check($this->config, 'a.<script>');
            self::fail();
        } catch (RejectedException $e) {
            self::assertStringStartsWith('Bu türde dosyalar alınmıyor.', $e->getMessage());
            self::assertStringNotContainsString('<script>', $e->getMessage());
        }
    }

    public function testOf(): void
    {
        self::assertSame('gz', Extension::of('yedek.tar.gz'));
        self::assertNull(Extension::of('Makefile'));
        self::assertNull(Extension::of('.env'));
    }
}
