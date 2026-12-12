<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Inspect\Extension;
use Aktar\Inspect\Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Saldırı derlemi: çift uzantılı adlar ve çok kimlikli (polyglot) dosyalar, ad denetimi ile içerik
 * denetiminin ardı ardına çalıştığı yoldan geçirilir. Her satır bilinen bir yükleme saldırısıdır; hiçbiri
 * içeri girmemeli. Karşı örnekler de var: zararsız dosyalar yanlışlıkla reddedilmemeli.
 */
final class SaldiriTest extends TestCase
{
    private const GIF = 'R0lGODdhAQABAIAAAAAAAAAAACwAAAAAAQABAAACAkQBADs=';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC';
    private const KABUK = '<?php system($_GET["c"]); ?>';

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-saldiri-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->config = Config::fromArray([
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'document_root' => "$this->root/www",
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'txt', 'csv', 'zip'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob("$this->root/karantina/*") ?: [] as $f) {
            unlink($f);
        }
        foreach (['karantina', 'dosyalar', 'www'] as $dir) {
            rmdir("$this->root/$dir");
        }
        rmdir($this->root);
    }

    /** Yükleme yolunun denetim adımları: ad, sonra karantinadaki içerik. Algılanan türü döner. */
    private function incele(string $name, string $content): string
    {
        $ext = Extension::check($this->config, $name);
        $path = "$this->root/karantina/" . bin2hex(random_bytes(6));
        file_put_contents($path, $content);

        return Signature::check($path, $ext, $name);
    }

    private static function jpeg(string $comment = ''): string
    {
        // SOI + JFIF APP0 + (isteğe bağlı COM yorumu) + EOI
        $com = $comment === '' ? '' : "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment;

        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . $com . "\xFF\xD9";
    }

    private static function png(string $text = ''): string
    {
        $png = base64_decode(self::PNG);
        if ($text === '') {
            return $png;
        }
        // IEND'den önce bir tEXt parçası
        $data = "Comment\0" . $text;
        $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));

        return substr($png, 0, -12) . $chunk . substr($png, -12);
    }

    /** @return iterable<string, array{string, string, string}> ad, içerik, beklenen neden */
    public static function saldirilar(): iterable
    {
        $jpg = self::jpeg();
        // Çift uzantı ve ad hileleri: içerik masum olsa da ad yüzünden reddedilir.
        yield 'kabuk.php.jpg' => ['kabuk.php.jpg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'büyük-küçük harf' => ['kabuk.pHp5.png', self::png(), RejectedException::EXTENSION_DOUBLE];
        yield 'phtml' => ['kabuk.phtml.jpeg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'phar' => ['kabuk.phar.gif', base64_decode(self::GIF), RejectedException::EXTENSION_DOUBLE];
        yield 'NUL baytı' => ["kabuk.php\0.jpg", $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'yazıyla %00' => ['kabuk.php%00.jpg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'IIS noktalı virgül' => ['kabuk.asp;.jpg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'NTFS akışı' => ['kabuk.php::$DATA.jpg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'bölünmez boşluk' => ["kabuk.php\u{00A0}.jpg", $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'üst üste noktalar' => ['kabuk..php...jpg', $jpg, RejectedException::EXTENSION_DOUBLE];
        yield 'htaccess iç parça' => ['a.htaccess.png', self::png(), RejectedException::EXTENSION_DOUBLE];
        yield 'yol ve çift uzantı' => ['../../www/kabuk.php.png', self::png(), RejectedException::EXTENSION_DOUBLE];
        yield 'ters uzantı' => ['kabuk.jpg.php', $jpg, RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'sonda nokta' => ['kabuk.jpg.php.', $jpg, RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'sağdan sola işaret' => ["resim\u{202E}gpj.php", $jpg, RejectedException::EXTENSION_NOT_ALLOWED];
        yield 'tam genişlik nokta' => ['kabuk.php．jpg', $jpg, RejectedException::EXTENSION_NOT_ALLOWED];
        // Masum ad, kötü içerik.
        yield 'görsel adlı betik' => ['foto.jpg', self::KABUK, RejectedException::SIGNATURE_EXECUTABLE];
        yield 'görsel adlı kabuk betiği' => ['rapor.pdf', "#!/bin/sh\nrm -rf /\n", RejectedException::SIGNATURE_EXECUTABLE];
        yield 'metin adlı HTML' => ['not.txt', "<!DOCTYPE html><html><script>alert(1)</script></html>", RejectedException::SIGNATURE_MISMATCH];
        yield 'uzantısı başka görsel' => ['foto.jpg', self::png(), RejectedException::SIGNATURE_MISMATCH];
        // Çok kimlikli: başlık gerçek, içinde PHP.
        yield 'GIF89a + PHP' => ['avatar.gif', 'GIF89a' . "\x01\x00\x01\x00\x00\x00\x00;" . self::KABUK, RejectedException::SIGNATURE_EXECUTABLE];
        yield 'gerçek GIF sonuna PHP' => ['avatar.gif', base64_decode(self::GIF) . self::KABUK, RejectedException::SIGNATURE_EXECUTABLE];
        yield 'JPEG yorumunda PHP' => ['foto.jpg', self::jpeg(self::KABUK), RejectedException::SIGNATURE_EXECUTABLE];
        yield 'PNG metin parçasında PHP' => ['foto.png', self::png(self::KABUK), RejectedException::SIGNATURE_EXECUTABLE];
        yield 'PDF içinde PHP' => ['belge.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n" . self::KABUK . "\n%%EOF\n", RejectedException::SIGNATURE_EXECUTABLE];
        yield 'büyük harf etiket' => ['avatar.gif', base64_decode(self::GIF) . '<?PHP eval($_POST[1]);', RejectedException::SIGNATURE_EXECUTABLE];
        yield 'phar kökü' => ['foto.jpg', self::jpeg('<?= 1; __HALT_COMPILER(); ?>'), RejectedException::SIGNATURE_EXECUTABLE];
        yield 'parça sınırında' => ['foto.jpg', self::jpeg(str_repeat('A', 65536 - 24) . self::KABUK), RejectedException::SIGNATURE_EXECUTABLE];
        yield 'CSV içinde kısa etiket' => ['liste.csv', "ad,not\nali,<?= `id` ?>\n", RejectedException::SIGNATURE_EXECUTABLE];
    }

    #[DataProvider('saldirilar')]
    public function testSaldiriIceriGiremez(string $name, string $content, string $reason): void
    {
        try {
            $type = $this->incele($name, $content);
            self::fail("$name içeri girdi (algılanan tür: $type)");
        } catch (RejectedException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
            self::assertStringNotContainsString($this->root, $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, string, string}> ad, içerik, beklenen tür */
    public static function zararsizlar(): iterable
    {
        yield 'noktalı ad' => ['tatil.2024.temmuz.jpg', self::jpeg(), 'image/jpeg'];
        yield 'adın başında php' => ['php.jpg', self::jpeg(), 'image/jpeg'];
        // Baştaki nokta temizlenir: ".php.jpg" → "php.jpg"; "php" artık uzantı değil, adın kendisi.
        yield 'noktayla başlayan' => ['.php.jpg', self::jpeg(), 'image/jpeg'];
        yield 'php ile başlayan iç parça' => ['notlar.php-dersi.txt', "Ders notları\n", 'text/plain'];
        yield 'phpstorm' => ['ekran.phpstorm.png', self::png(), 'image/png'];
        yield 'JPEG yorumunda kısa etiket dizisi' => ['foto.jpg', self::jpeg("x<?=y"), 'image/jpeg'];
        yield 'PHP anlatan metin' => ['ders.txt', "PHP etiketi küçük harfle <?ph değil, tam yazılır.\n", 'text/plain'];
    }

    #[DataProvider('zararsizlar')]
    public function testZararsizDosyaGecer(string $name, string $content, string $type): void
    {
        self::assertSame($type, $this->incele($name, $content));
    }
}
