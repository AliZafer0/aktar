<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    /** 1×1 piksellik gerçek görseller (GD ile üretildi), küçük bir ZIP ve gerçek bir ELF başlığı. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC';
    private const GIF = 'R0lGODdhAQABAIAAAAAAAAAAACwAAAAAAQABAAACAkQBADs=';
    private const WEBP = 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v02aAA=';
    private const ZIP = 'UEsDBBQAAAAAAFUEjV2DFtyMAQAAAAEAAAAFAAAAYS50eHR4UEsBAhQDFAAAAAAAVQSNXYMW3IwBAAAAAQAAAAUAAAAAAAAAAAAAAIABAAAAAGEudHh0UEsFBgAAAAABAAEAMwAAACQAAAAAAA==';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/aktar-imza-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob("$this->dir/*") ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function file(string $content): string
    {
        $path = "$this->dir/" . bin2hex(random_bytes(6));   // karantinadaki gibi uzantısız
        file_put_contents($path, $content);

        return $path;
    }

    private static function jpeg(): string
    {
        // En küçük geçerli JPEG başlığı: SOI + JFIF APP0 + EOI. libmagic için yeterli.
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
    }

    /** @return iterable<string, array{string, string, string}> içerik, uzantı, beklenen tür */
    public static function matching(): iterable
    {
        yield 'png' => [base64_decode(self::PNG), 'png', 'image/png'];
        yield 'jpg' => [self::jpeg(), 'jpg', 'image/jpeg'];
        yield 'jpeg takma adı' => [self::jpeg(), 'JPEG', 'image/jpeg'];
        yield 'gif' => [base64_decode(self::GIF), 'gif', 'image/gif'];
        yield 'webp' => [base64_decode(self::WEBP), 'webp', 'image/webp'];
        yield 'pdf' => ["%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'pdf', 'application/pdf'];
        yield 'txt' => ["Merhaba dünya\nikinci satır\n", 'txt', 'text/plain'];
        yield 'csv' => ["ad,yas\nali,30\nveli,40\n", 'csv', 'text/csv'];
        yield 'zip' => [base64_decode(self::ZIP), 'zip', 'application/zip'];
        yield 'php sözü geçen metin' => ["PHP'de <? kısa etiketi kapalı olmalı.\n", 'txt', 'text/plain'];
    }

    #[DataProvider('matching')]
    public function testUyanIcerikGecer(string $content, string $ext, string $type): void
    {
        self::assertSame($type, Signature::check($this->file($content), $ext, "dosya.$ext"));
    }

    /** @return iterable<string, array{string, string, string}> içerik, uzantı, önerilen uzantı */
    public static function mismatched(): iterable
    {
        yield 'jpg adlı png' => [base64_decode(self::PNG), 'jpg', '.png'];
        yield 'png adlı pdf' => ["%PDF-1.4\n%%EOF\n", 'png', '.pdf'];
        yield 'pdf adlı metin' => ["sadece metin\n", 'pdf', '.txt'];
        yield 'gif adlı html' => ['<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'gif', 'HTML sayfası'];
        yield 'jpg adlı rastgele veri' => [str_repeat("\x00\x9a\x13\xfe", 32), 'jpg', 'jpg'];
    }

    #[DataProvider('mismatched')]
    public function testUyusmayanIcerikReddedilir(string $content, string $ext, string $inMessage): void
    {
        try {
            Signature::check($this->file($content), $ext, "foto.$ext");
            self::fail('reddedilmeliydi');
        } catch (RejectedException $e) {
            self::assertSame(RejectedException::SIGNATURE_MISMATCH, $e->reason);
            self::assertStringContainsString($inMessage, $e->getMessage());
            self::assertSame("foto.$ext", $e->clientName);
            self::assertStringNotContainsString($this->dir, $e->getMessage(), 'mesajda yol olmamalı');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function executable(): iterable
    {
        yield 'txt adlı php' => ["<?php echo 1;\n", 'txt'];
        yield 'jpg adlı php' => ["<?php system(\$_GET['c']);", 'jpg'];
        yield 'csv adlı kabuk betiği' => ["#!/bin/sh\nrm -rf /\n", 'csv'];
        yield 'pdf adlı windows programı' => ["MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff" . str_repeat("\0", 100), 'pdf'];
        yield 'metnin ortasında php' => ["Merhaba\n<?php system(\$_GET['c']); ?>\n", 'txt'];
        yield 'büyük harfli etiket' => ["ad,yas\n<?PHP eval(\$x);\n", 'csv'];
        yield 'kısa yankı etiketi' => ['{"a":"<?= `id` ?>"}', 'json'];
    }

    #[DataProvider('executable')]
    public function testCalistirilabilirIcerikHerZamanReddedilir(string $content, string $ext): void
    {
        try {
            Signature::check($this->file($content), $ext);
            self::fail('reddedilmeliydi');
        } catch (RejectedException $e) {
            self::assertSame(RejectedException::SIGNATURE_EXECUTABLE, $e->reason);
            self::assertNotNull($e->detail);
        }
    }

    public function testGercekElfProgramiReddedilir(): void
    {
        $elf = PHP_BINARY;   // çalışan PHP'nin kendisi gerçek bir program
        if (PHP_OS_FAMILY !== 'Linux' || !is_readable($elf)) {
            self::markTestSkipped('Linux ELF gerekli');
        }
        $this->expectException(RejectedException::class);
        Signature::check($this->file((string) file_get_contents($elf, length: 65536)), 'txt');
    }

    public function testParcaSinirinaDusenEtiketKacmaz(): void
    {
        $content = str_repeat('a', 65536 - 2) . '<?php echo 1;';
        $this->expectExceptionMessage('PHP etiketi');
        Signature::check($this->file($content), 'txt');
    }

    public function testBilinmeyenUzantiAyarHatasidir(): void
    {
        $this->expectException(ConfigurationException::class);
        Signature::check($this->file('x'), 'abc');
    }

    public function testEkTurlerleGenisletilebilir(): void
    {
        $path = $this->file("ad;yas\nali;30\n");
        self::assertSame('text/plain', Signature::check($path, 'tsv', '', ['tsv' => ['text/plain']]));
    }

    public function testOkunamayanDosyaSunucuHatasidir(): void
    {
        try {
            Signature::check("$this->dir/yok", 'png');
            self::fail('reddedilmeliydi');
        } catch (RejectedException $e) {
            self::assertTrue($e->isServerFault());
        }
    }
}
