<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\AktarException;
use Aktar\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-test-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->root = realpath($this->root);
    }

    protected function tearDown(): void
    {
        foreach (['karantina', 'dosyalar', 'www/ic', 'www'] as $dir) {
            if (is_link("$this->root/$dir")) {
                unlink("$this->root/$dir");
            } elseif (is_dir("$this->root/$dir")) {
                rmdir("$this->root/$dir");
            }
        }
        @unlink("$this->root/bag");
        rmdir($this->root);
    }

    /** @param array<string, mixed> $extra */
    private function config(array $extra = []): Config
    {
        return Config::fromArray($extra + [
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
        ]);
    }

    private function expectError(string $message, callable $fn): void
    {
        try {
            $fn();
        } catch (ConfigurationException $e) {
            self::assertInstanceOf(AktarException::class, $e);
            self::assertStringContainsString($message, $e->getMessage());
            return;
        }
        self::fail("ConfigurationException bekleniyordu: $message");
    }

    public function testDefaults(): void
    {
        $c = $this->config();
        self::assertSame("$this->root/karantina", $c->quarantineDir);
        self::assertSame(10 * 1048576, $c->maxFileSize);
        self::assertSame(10, $c->maxFiles);
        self::assertSame(100 * 1048576, $c->maxTotalSize, 'varsayılan toplam = dosya sınırı × dosya sayısı');
        self::assertSame(['gif', 'jpeg', 'jpg', 'pdf', 'png', 'txt', 'webp'], $c->allowedExtensions);
        self::assertSame(0640, $c->fileMode);
        self::assertSame(0750, $c->dirMode);
    }

    public function testNamedConstructorAndRoundTrip(): void
    {
        $c = new Config(
            quarantineDir: "$this->root/karantina/",
            destinationDir: "$this->root/dosyalar/./",
            maxFileSize: '2.5M',
            maxTotalSize: '1G',
            maxFiles: 3,
            allowedExtensions: ['.PNG', 'png', ' Jpg '],
        );
        self::assertSame("$this->root/karantina", $c->quarantineDir);
        self::assertSame("$this->root/dosyalar", $c->destinationDir);
        self::assertSame(2621440, $c->maxFileSize);
        self::assertSame(1073741824, $c->maxTotalSize);
        self::assertSame(['jpg', 'png'], $c->allowedExtensions, 'küçük harf, noktasız, tekrarsız, sıralı');
        self::assertTrue($c->allowsExtension('.JPG'));
        self::assertFalse($c->allowsExtension('gif'));

        self::assertEquals($c, Config::fromArray($c->toArray()));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badOptions(): iterable
    {
        yield 'yazım hatası' => [['max_filesize' => '1M'], '"max_file_size" mı demek istedin'];
        yield 'bilinmeyen' => [['renk' => 'mavi'], 'bilinmeyen ayar: "renk"'];
        yield 'yanlış tür' => [['max_files' => '10'], 'max_files: int bekleniyordu, string verildi'];
        yield 'anlaşılmayan boyut' => [['max_file_size' => '10 megabayt'], 'anlaşılamadı'];
        yield 'negatif boyut' => [['max_file_size' => -5], 'negatif'];
        yield 'sıfır boyut' => [['max_file_size' => 0], 'en az 1 bayt'];
        yield 'çok dosya' => [['max_files' => 5000], '1 ile 1000'];
        yield 'toplam küçük' => [['max_file_size' => '10M', 'max_total_size' => '5M'], 'küçük olamaz'];
        yield 'boş uzantı listesi' => [['allowed_extensions' => []], 'en az bir'];
        yield 'php' => [['allowed_extensions' => ['jpg', 'PHP']], '"php" sunucuda çalıştırılabilir'];
        yield 'phar' => [['allowed_extensions' => ['.phar']], 'izin verilemez'];
        yield 'htaccess' => [['allowed_extensions' => ['htaccess']], 'izin verilemez'];
        yield 'çift uzantı' => [['allowed_extensions' => ['php.jpg']], 'geçersiz'];
        yield 'uzantı nesne' => [['allowed_extensions' => [['jpg']]], 'metin olmalı'];
        yield 'çalıştırılabilir dosya izni' => [['file_mode' => 0750], 'çalıştırma izni'];
        yield 'herkese yazma' => [['dir_mode' => 0777], 'herkese yazma'];
        yield 'okunamaz dosya' => [['file_mode' => 0040], 'okuyabilmeli'];
        yield 'girilemez dizin' => [['dir_mode' => 0640], 'geçiş izni'];
        yield 'izin taşması' => [['file_mode' => 01640], '0000–0777'];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('badOptions')]
    public function testRejectsBadOptions(array $options, string $message): void
    {
        $this->expectError($message, fn () => $this->config($options));
    }

    public function testRequiredDirectories(): void
    {
        $this->expectError('quarantine_dir: zorunlu', fn () => Config::fromArray(['destination_dir' => '/tmp']));
        $this->expectError('mutlak yol', fn () => Config::fromArray(['quarantine_dir' => 'karantina', 'destination_dir' => '/tmp']));
        $this->expectError('geçersiz yol', fn () => Config::fromArray(['quarantine_dir' => "/tmp/a\0b", 'destination_dir' => '/tmp']));
    }

    public function testDirectoryRules(): void
    {
        $r = $this->root;
        $this->expectError('aynı dizin', fn () => new Config("$r/dosyalar", "$r/dosyalar/"));
        $this->expectError('destination_dir\'in içinde', fn () => new Config("$r/dosyalar/karantina", "$r/dosyalar"));
        $this->expectError('quarantine_dir\'in içinde', fn () => new Config("$r/karantina", "$r/karantina/temiz"));
        $this->expectError('web kökünün', fn () => new Config("$r/www/yukleme", "$r/dosyalar", "$r/www"));
        $this->expectError('document_root, quarantine_dir', fn () => new Config($r, "/srv/baska-bir-yer", "$r/www"));

        // Hedefin web kökünde olması uygulamanın seçimidir (temiz dosyalar herkese açık olabilir).
        self::assertSame("$r/www/dosyalar", (new Config("$r/karantina", "$r/www/dosyalar", "$r/www"))->destinationDir);
    }

    public function testDotDotAndSymlinkTricksAreResolved(): void
    {
        $r = $this->root;
        $this->expectError('web kökünün', fn () => new Config("$r/karantina/../www/gizli", "$r/dosyalar", "$r/www"));

        // Web kökünün dışında görünen ama web köküne giden bir bağlantı.
        symlink("$r/www", "$r/bag");
        $this->expectError('web kökünün', fn () => new Config("$r/bag", "$r/dosyalar", "$r/www"));
        $this->expectError('web kökünün', fn () => new Config("$r/bag/henuz-yok", "$r/dosyalar", "$r/www"));
    }

    public function testEffectiveLimitAndWarnings(): void
    {
        $c = $this->config(['max_file_size' => '20M']);
        self::assertSame(8 * 1048576, $c->effectiveMaxFileSize(['upload_max_filesize' => '8M', 'post_max_size' => '16M']));
        self::assertSame(20 * 1048576, $c->effectiveMaxFileSize(['upload_max_filesize' => '0', 'post_max_size' => '-1']), 'sınırsız php.ini değerleri yok sayılır');
        self::assertSame(1024, $c->effectiveMaxFileSize(['upload_max_filesize' => '1k', 'post_max_size' => false]));

        $w = $c->warnings(['upload_max_filesize' => '2M', 'post_max_size' => '8M']);
        self::assertCount(1, $w);
        self::assertStringContainsString('2 MB', $w[0]);
        self::assertStringContainsString('20 MB', $w[0]);

        rmdir("$this->root/dosyalar");
        $w = $c->warnings(['upload_max_filesize' => '100M', 'post_max_size' => '100M']);
        self::assertSame(["destination_dir yok: $this->root/dosyalar"], $w);
        mkdir("$this->root/dosyalar");
    }

    public function testIsImmutable(): void
    {
        $c = $this->config();
        $this->expectException(\Error::class);
        /** @phpstan-ignore-next-line */
        $c->maxFileSize = 1;
    }
}
