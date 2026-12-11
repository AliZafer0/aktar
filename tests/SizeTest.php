<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Size;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SizeTest extends TestCase
{
    private const INI = ['upload_max_filesize' => '20M', 'post_max_size' => '25M'];

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-boy-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->config = Config::fromArray([
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'max_file_size' => '5M',
            'max_total_size' => '8M',
            'max_files' => 3,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            rmdir("$this->root/$dir");
        }
        rmdir($this->root);
    }

    private static function reject(callable $fn): RejectedException
    {
        try {
            $fn();
        } catch (RejectedException $e) {
            return $e;
        }
        self::fail('RejectedException bekleniyordu');
    }

    public function testUploadErrOkGecer(): void
    {
        Size::checkUploadError($this->config, UPLOAD_ERR_OK, 'a.jpg', self::INI);
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function phpErrors(): iterable
    {
        yield 'INI_SIZE' => [UPLOAD_ERR_INI_SIZE, RejectedException::TOO_LARGE, 'Dosya çok büyük. En çok 5 MB olabilir.'];
        yield 'FORM_SIZE' => [UPLOAD_ERR_FORM_SIZE, RejectedException::TOO_LARGE, 'Dosya çok büyük. En çok 5 MB olabilir.'];
        yield 'PARTIAL' => [UPLOAD_ERR_PARTIAL, RejectedException::PARTIAL, 'Dosya yarım geldi; bağlantı kesilmiş olabilir. Yeniden dene.'];
        yield 'NO_FILE' => [UPLOAD_ERR_NO_FILE, RejectedException::NO_FILE, 'Dosya seçilmedi.'];
        yield 'NO_TMP_DIR' => [UPLOAD_ERR_NO_TMP_DIR, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.'];
        yield 'CANT_WRITE' => [UPLOAD_ERR_CANT_WRITE, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.'];
        yield 'EXTENSION' => [UPLOAD_ERR_EXTENSION, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.'];
        yield 'bilinmeyen' => [99, RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.'];
    }

    #[DataProvider('phpErrors')]
    public function testPhpHataKodlariCevrilir(int $code, string $reason, string $message): void
    {
        $e = self::reject(fn () => Size::checkUploadError($this->config, $code, "../x/fatura\u{202E}.pdf", self::INI));
        self::assertSame($reason, $e->reason);
        self::assertSame($message, $e->getMessage());
        self::assertSame('fatura.pdf', $e->clientName);
        self::assertSame($reason === RejectedException::SERVER_ERROR, $e->isServerFault());
        self::assertNotNull($e->detail);
        self::assertStringNotContainsString('UPLOAD_ERR', $e->getMessage(), 'teknik ad kullanıcıya gösterilmez');
    }

    public function testSunucuHatasiAyrintisiGunlukIcin(): void
    {
        $e = self::reject(fn () => Size::checkUploadError($this->config, UPLOAD_ERR_NO_TMP_DIR, '', self::INI));
        self::assertStringContainsString('upload_tmp_dir', (string) $e->detail);
        self::assertNull($e->clientName);
    }

    public function testMesajGecerliSiniriSoyler(): void
    {
        // php.ini sınırı ayardan küçükse kullanıcıya yazılan sınır php.ini'ninkidir.
        $e = self::reject(fn () => Size::checkUploadError($this->config, UPLOAD_ERR_INI_SIZE, 'a.jpg', ['upload_max_filesize' => '2M', 'post_max_size' => '8M']));
        self::assertSame('Dosya çok büyük. En çok 2 MB olabilir.', $e->getMessage());
    }

    public function testDosyaBoyutu(): void
    {
        Size::checkFile($this->config, 5 * 1048576, 'a.jpg', self::INI);
        $e = self::reject(fn () => Size::checkFile($this->config, 5 * 1048576 + 1, 'a.jpg', self::INI));
        self::assertSame(RejectedException::TOO_LARGE, $e->reason);
        self::assertSame('Dosya çok büyük (5 MB). En çok 5 MB olabilir.', $e->getMessage());
        $e = self::reject(fn () => Size::checkFile($this->config, 7 * 1048576, 'a.jpg', self::INI));
        self::assertSame('Dosya çok büyük (7 MB). En çok 5 MB olabilir.', $e->getMessage());
        $e = self::reject(fn () => Size::checkFile($this->config, 0, 'bos.txt', self::INI));
        self::assertSame(RejectedException::EMPTY_FILE, $e->reason);
    }

    public function testToplamVeAdet(): void
    {
        Size::checkBatch($this->config, [3 * 1048576, 3 * 1048576]);
        $e = self::reject(fn () => Size::checkBatch($this->config, [1, 1, 1, 1]));
        self::assertSame(RejectedException::TOO_MANY, $e->reason);
        self::assertSame('Bir seferde en çok 3 dosya gönderilebilir (4 seçildi).', $e->getMessage());
        $e = self::reject(fn () => Size::checkBatch($this->config, [4 * 1048576, 4 * 1048576, 1048576]));
        self::assertSame(RejectedException::TOTAL_TOO_LARGE, $e->reason);
        self::assertSame('Dosyaların toplamı çok büyük (9 MB). Bir seferde en çok 8 MB gönderilebilir.', $e->getMessage());
    }

    public function testPostMaxSizeAsimiTaninir(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => (string) (30 * 1048576)];
        $e = self::reject(fn () => Size::checkPostOverflow($server, [], [], self::INI));
        self::assertSame(RejectedException::TOTAL_TOO_LARGE, $e->reason);
        self::assertSame('Gönderilen dosyalar çok büyük (30 MB). Bir seferde en çok 25 MB gönderilebilir.', $e->getMessage());
        self::assertStringContainsString('post_max_size', (string) $e->detail);

        // Sınırın altında, dosya gelmiş, GET isteği ya da sınırsız post_max_size: sorun yok.
        Size::checkPostOverflow(['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => '100'], [], [], self::INI);
        Size::checkPostOverflow($server, ['belge' => []], [], self::INI);
        Size::checkPostOverflow(['REQUEST_METHOD' => 'GET', 'CONTENT_LENGTH' => (string) (30 * 1048576)], [], [], self::INI);
        Size::checkPostOverflow($server, [], [], ['post_max_size' => '0']);
        $this->addToAssertionCount(4);
    }
}
