<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Pipeline\ImageStage;
use Aktar\Pipeline\Pipeline;
use Aktar\Reasons;
use Aktar\Sanitize\ImageSanitizer;
use Aktar\Sanitize\MetaScan;
use Aktar\Upload\Entry;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Görsel temizleme: meta veri bulma, yeniden kodlama, hatta içerik değiştirme.
 * Örnek görseller GD ile üretilir, meta veri bölütleri elle eklenir (depoda ikili dosya yok).
 */
#[RequiresPhpExtension('gd')]
final class ImageSanitizeTest extends TestCase
{
    private const PAYLOAD = "<?php system(\$_GET['c']); ?>";

    // ---------- örnek üretimi ----------

    private static function canvas(int $w = 40, int $h = 30, bool $alpha = false): \GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
            imagefilledrectangle($im, 10, 10, 29, 19, imagecolorallocatealpha($im, 200, 40, 40, 0));
            return $im;
        }
        for ($x = 0; $x < $w; $x++) {
            imageline($im, $x, 0, $x, $h - 1, imagecolorallocate($im, $x * 6 % 256, 120, 255 - $x * 6 % 256));
        }
        return $im;
    }

    private static function gd(string $fn, \GdImage $im, mixed ...$args): string
    {
        ob_start();
        $fn($im, null, ...$args);
        return (string) ob_get_clean();
    }

    /** GPS göstergeli küçük bir TIFF (EXIF) gövdesi. */
    private static function tiff(bool $bigEndian = false): string
    {
        $p16 = $bigEndian ? 'n' : 'v';
        $p32 = $bigEndian ? 'N' : 'V';
        $t = ($bigEndian ? 'MM' : 'II') . pack($p16, 42) . pack($p32, 8);
        $t .= pack($p16, 2);
        $t .= pack($p16, 0x010F) . pack($p16, 2) . pack($p32, 4) . "Ali\x00";           // Make
        $t .= pack($p16, 0x8825) . pack($p16, 4) . pack($p32, 1) . pack($p32, 38); // GPS IFD
        $t .= pack($p32, 0);
        return $t . pack($p16, 0) . pack($p32, 0); // boş GPS dizini
    }

    private static function seg(int $marker, string $data): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
    }

    private static function dirtyJpeg(string $tail = self::PAYLOAD . "PK\x03\x04"): string
    {
        $j = self::gd('imagejpeg', self::canvas(), 90);
        $meta = self::seg(0xE1, "Exif\x00\x00" . self::tiff())
            . self::seg(0xE1, "http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta/>")
            . self::seg(0xE2, "ICC_PROFILE\x00\x01\x01" . str_repeat('p', 40))
            . self::seg(0xED, "Photoshop 3.0\x008BIM")
            . self::seg(0xFE, 'gizli not');
        return "\xFF\xD8" . $meta . substr($j, 2) . $tail;
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function dirtyPng(): string
    {
        $p = self::gd('imagepng', self::canvas(alpha: true));
        $iend = strrpos($p, 'IEND') - 4;
        $extra = self::chunk('tEXt', "Author\x00Ali")
            . self::chunk('iTXt', "XML:com.adobe.xmp\x00\x00\x00\x00\x00<x/>")
            . self::chunk('eXIf', self::tiff(true))
            . self::chunk('iCCP', "sRGB\x00\x00" . gzcompress('profil'))
            . self::chunk('tIME', "\x07\xEA\x0C\x19\x00\x00\x00");
        return substr($p, 0, $iend) . $extra . substr($p, $iend) . self::PAYLOAD;
    }

    /** GD'nin tek kareli GIF'inden iki kareli, döngülü GIF. */
    private static function animatedGif(): string
    {
        $g = self::gd('imagegif', self::canvas(16, 12));
        $flags = ord($g[10]);
        $start = 13 + (($flags & 0x80) ? 3 * (2 << ($flags & 7)) : 0);
        $frame = substr($g, $start, -1); // ';' hariç
        $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        return substr($g, 0, $start) . $loop . $frame . $frame . "\x21\xFE\x04yrum\x00;";
    }

    /** VP8X genişletilmiş biçimde, EXIF ve XMP parçalı WebP. */
    private static function dirtyWebp(): string
    {
        $w = self::gd('imagewebp', self::canvas(), 80);
        $vp8 = substr($w, 12); // "VP8 " parçası
        $exif = 'EXIF' . pack('V', strlen(self::tiff())) . self::tiff();
        $xmp = 'XMP ' . pack('V', 4) . '<x/>';
        $vp8x = 'VP8X' . pack('V', 10) . chr(0x08 | 0x04) . "\x00\x00\x00" . substr(pack('V', 39), 0, 3) . substr(pack('V', 29), 0, 3);
        $body = 'WEBP' . $vp8x . $vp8 . $exif . $xmp;
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    // ---------- MetaScan ----------

    public function testFindsMetadataInEveryFormat(): void
    {
        self::assertSame(['gps', 'exif', 'xmp', 'iptc', 'icc', 'comment', 'trailing'], MetaScan::scan(self::dirtyJpeg(), 'image/jpeg')['found']);
        self::assertSame(['gps', 'exif', 'xmp', 'icc', 'text', 'time', 'trailing'], MetaScan::scan(self::dirtyPng(), 'image/png')['found'], 'büyük sonlu (MM) EXIF de');
        self::assertSame(['gps', 'exif', 'xmp'], MetaScan::scan(self::dirtyWebp(), 'image/webp')['found']);
        $gif = MetaScan::scan(self::animatedGif(), 'image/gif');
        self::assertSame(['comment'], $gif['found'], 'NETSCAPE döngü uzantısı meta veri sayılmaz');
        self::assertSame([2, true], [$gif['frames'], $gif['animated']]);
    }

    public function testCleanGdOutputHasNothingButGdComment(): void
    {
        $j = self::gd('imagejpeg', self::canvas(), 80);
        self::assertSame(['comment'], MetaScan::scan($j, 'image/jpeg')['found'], 'GD "CREATOR: gd-jpeg" yorumu yazar');
        self::assertSame([], MetaScan::scan(MetaScan::stripJpegComments($j), 'image/jpeg')['found']);
        self::assertSame([], MetaScan::scan(self::gd('imagepng', self::canvas()), 'image/png')['found']);
        self::assertTrue(MetaScan::scan("\xFF\xD8\xFF\xE1\xFF\xFFkısa", 'image/jpeg')['broken']);
        self::assertSame('konum (GPS), renk profili', MetaScan::describe(['gps', 'icc']));
    }

    // ---------- ImageSanitizer ----------

    public function testReencodedJpegKeepsPixelsDropsEverythingElse(): void
    {
        $r = (new ImageSanitizer())->reencode(self::dirtyJpeg(), 'image/jpeg');
        self::assertSame([40, 30], [$r['width'], $r['height']]);
        self::assertSame(['gps', 'exif', 'xmp', 'iptc', 'icc', 'comment', 'trailing'], $r['removed']);
        self::assertSame([], MetaScan::scan($r['bytes'], 'image/jpeg')['found']);
        self::assertStringNotContainsString('<?php', $r['bytes']);
        self::assertStringNotContainsString('gd-jpeg', $r['bytes']);
        self::assertStringNotContainsString('Ali', $r['bytes']);
        $back = imagecreatefromstring($r['bytes']);
        self::assertInstanceOf(\GdImage::class, $back);
        // renkler korunur (JPEG kaybı payıyla)
        $c = imagecolorsforindex($back, imagecolorat($back, 20, 15));
        self::assertEqualsWithDelta(120, $c['green'], 12);
    }

    public function testPngKeepsTransparency(): void
    {
        $r = (new ImageSanitizer())->reencode(self::dirtyPng(), 'image/png');
        self::assertSame([], MetaScan::scan($r['bytes'], 'image/png')['found']);
        $back = imagecreatefromstring($r['bytes']);
        self::assertSame(127, imagecolorsforindex($back, imagecolorat($back, 2, 2))['alpha'], 'saydam köşe saydam kalır');
        self::assertSame(0, imagecolorsforindex($back, imagecolorat($back, 15, 15))['alpha']);
    }

    public function testWebpAndBmp(): void
    {
        $r = (new ImageSanitizer())->reencode(self::dirtyWebp(), 'image/webp');
        self::assertSame(['gps', 'exif', 'xmp'], $r['removed']);
        self::assertSame([], MetaScan::scan($r['bytes'], 'image/webp')['found']);
        self::assertSame([40, 30], [$r['width'], $r['height']]);
        if (ImageSanitizer::available('image/bmp')) {
            $b = (new ImageSanitizer())->reencode(self::gd('imagebmp', self::canvas()) . self::PAYLOAD, 'image/bmp');
            self::assertStringNotContainsString('<?php', $b['bytes']);
        }
    }

    public function testAnimatedImages(): void
    {
        $r = (new ImageSanitizer())->reencode(self::animatedGif(), 'image/gif');
        self::assertTrue($r['first_frame_only']);
        self::assertSame(2, $r['frames']);
        self::assertSame(1, MetaScan::scan($r['bytes'], 'image/gif')['frames']);

        $this->assertRejected(fn () => (new ImageSanitizer(['animated' => 'reject']))->reencode(self::animatedGif(), 'image/gif', 'kedi.gif'), RejectedException::IMAGE_ANIMATED);
        // hareketli WebP'yi GD okuyamaz: ayar ne olursa olsun reddedilir
        $anim = 'WEBP' . 'VP8X' . pack('V', 10) . "\x02\x00\x00\x00\x0F\x00\x00\x0F\x00\x00" . 'ANIM' . pack('V', 6) . str_repeat("\x00", 6);
        $this->assertRejected(fn () => (new ImageSanitizer())->reencode('RIFF' . pack('V', strlen($anim)) . $anim, 'image/webp'), RejectedException::IMAGE_ANIMATED);
    }

    public function testBrokenImageIsRejectedForTheUser(): void
    {
        $j = self::gd('imagejpeg', self::canvas(), 90);
        $e = $this->assertRejected(fn () => (new ImageSanitizer())->reencode(substr($j, 0, 200), 'image/jpeg', 'yarım.jpg'), RejectedException::IMAGE_UNREADABLE);
        self::assertSame('yarım.jpg', $e->clientName);
        self::assertTrue(Reasons::describe(RejectedException::IMAGE_UNREADABLE)['fix']);
    }

    public function testOptionsAreValidated(): void
    {
        foreach ([['jpeg_quality' => 0], ['png_level' => 10], ['animated' => 'hepsi'], ['kalite' => 80], ['webp_quality' => '90']] as $bad) {
            try {
                new ImageSanitizer($bad);
                self::fail(json_encode($bad));
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(ConfigurationException::class);
        (new ImageSanitizer())->reencode('x', 'image/svg+xml');
    }

    // ---------- hatta ----------

    public function testPipelineReplacesQuarantinedContent(): void
    {
        $root = sys_get_temp_dir() . '/aktar-gorsel-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www', 'gelen'] as $d) {
            mkdir("$root/$d", 0750, true);
        }
        $root = (string) realpath($root);
        try {
            $config = Config::fromArray([
                'quarantine_dir' => "$root/karantina", 'destination_dir' => "$root/dosyalar", 'document_root' => "$root/www",
                'allowed_extensions' => ['jpg', 'png', 'txt'], 'max_file_size' => '1M',
            ]);
            $entry = static function (string $name, string $content) use ($root): Entry {
                $p = "$root/gelen/" . bin2hex(random_bytes(6));
                file_put_contents($p, $content);
                return new Entry($name, $p, strlen($content), UPLOAD_ERR_OK, uploaded: false);
            };
            $dirty = self::dirtyJpeg("sona eklenmiş gizli veri");
            $report = (new Pipeline($config))->withStage(new ImageStage())->process([
                $entry('tatil.jpg', $dirty),
                $entry('yarım.png', substr(self::gd('imagepng', self::canvas()), 0, 120)),
                $entry('not.txt', 'merhaba'),
                $entry('cokkimlik.jpg', self::dirtyJpeg()),
            ]);
            [$jpg, $broken, $txt, $poly] = $report->results;
            self::assertSame([RejectedException::SIGNATURE_EXECUTABLE, 'imza'], [$poly->reason, $poly->stage], 'gömülü PHP görsel aşamasından önce durur');

            self::assertTrue($jpg->isAccepted());
            self::assertSame('image/jpeg', $jpg->type);
            self::assertStringContainsString('konum (GPS)', $jpg->notes['görsel']);
            $stored = (string) file_get_contents($jpg->file->path);
            self::assertSame(hash('sha256', $stored), $jpg->file->sha256, 'özet yeni içeriğin');
            self::assertSame(strlen($stored), $jpg->file->size);
            self::assertNotSame(hash('sha256', $dirty), $jpg->file->sha256);
            self::assertSame([], MetaScan::scan($stored, 'image/jpeg')['found']);
            self::assertSame('tatil.jpg', $jpg->file->clientName);

            self::assertSame(RejectedException::IMAGE_UNREADABLE, $broken->reason);
            self::assertSame('görsel', $broken->stage);
            self::assertTrue($txt->isAccepted());
            self::assertSame([], $txt->notes, 'metne dokunulmaz');

            $files = iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/karantina", \FilesystemIterator::SKIP_DOTS)));
            self::assertCount(2, array_filter($files, static fn ($f) => $f->isFile()), 'eski içerik ve reddedilen görsel karantinada kalmaz');
        } finally {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($root);
        }
    }

    private function assertRejected(callable $fn, string $reason): RejectedException
    {
        try {
            $fn();
        } catch (RejectedException $e) {
            self::assertSame($reason, $e->reason);
            return $e;
        }
        self::fail("$reason bekleniyordu");
    }
}
