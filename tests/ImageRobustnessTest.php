<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Exception\RejectedException;
use Aktar\Sanitize\ImageSanitizer;
use Aktar\Sanitize\MetaScan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Görsel temizlemenin saldırgan girdiye dayanıklılığı: kesik ve bozuk dosyalar, yalan uzunluklar,
 * çok dilli (polyglot) dosyalar, ikinci geçiş. Ölçüt her durumda aynı: ya temiz bir görsel çıkar
 * ya da kullanıcıya açıklanabilen bir RejectedException; başka hata, uyarı ya da kalan meta veri yok.
 */
#[RequiresPhpExtension('gd')]
final class ImageRobustnessTest extends TestCase
{
    use GorselOrnekleri;

    /** @return array<string, array{string}> */
    public static function types(): array
    {
        return ['jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp'], 'gif' => ['image/gif']];
    }

    private static function sample(string $type): string
    {
        return match ($type) {
            'image/jpeg' => self::dirtyJpeg(),
            'image/png' => self::dirtyPng(),
            'image/webp' => self::dirtyWebp(),
            'image/gif' => self::animatedGif(),
            'image/avif' => self::dirtyAvif(),
        };
    }

    /** PNG parçalarının CRC'sini yeniden hesaplar: bozma, libpng'nin CRC denetimine takılmadan çözücüye ulaşsın. */
    private static function fixPngCrc(string $p): string
    {
        for ($i = 8; $i + 12 <= strlen($p);) {
            $len = unpack('N', $p, $i)[1];
            if ($len > strlen($p) - $i - 12) {
                break;
            }
            $p = substr_replace($p, pack('N', crc32(substr($p, $i + 4, 4 + $len))), $i + 8 + $len, 4);
            $i += 12 + $len;
        }
        return $p;
    }

    /**
     * Sabit tohumlu bozma: her yüzde birlik kesik + rastgele 1–4 bayt değişimi.
     *
     * @return \Generator<string, string>
     */
    private static function variants(string $b, string $type, int $flips): \Generator
    {
        $n = strlen($b);
        for ($k = 0; $k < $n; $k += max(1, intdiv($n, 100))) {
            yield "ilk $k bayt" => substr($b, 0, $k);
        }
        mt_srand(crc32($type));
        for ($r = 0; $r < $flips; $r++) {
            $x = $b;
            for ($q = 0; $q <= $r % 4; $q++) {
                $x[mt_rand(0, $n - 1)] = chr(mt_rand(0, 255));
            }
            yield "bozma $r" => $type === 'image/png' ? self::fixPngCrc($x) : $x;
        }
    }

    #[DataProvider('types')]
    public function testCorruptInputEndsCleanOrRejected(string $type): void
    {
        $sanitizer = new ImageSanitizer();
        $cleaned = $rejected = 0;
        foreach (self::variants(self::sample($type), $type, 150) as $name => $x) {
            $scan = MetaScan::scan($x, $type);
            self::assertIsBool($scan['broken'], $name);
            self::assertContains(MetaScan::orientation($x, $type), range(1, 8), $name);
            try {
                $r = $sanitizer->reencode($x, $type);
            } catch (RejectedException $e) {
                self::assertContains($e->reason, [RejectedException::IMAGE_UNREADABLE, RejectedException::IMAGE_TOO_LARGE, RejectedException::IMAGE_ANIMATED, RejectedException::SIGNATURE_EXECUTABLE], $name);
                $rejected++;
                continue;
            }
            // reencode çıktıyı kendisi de tarar; burada bağımsız olarak yeniden bakılır
            $left = MetaScan::scan($r['bytes'], $type);
            self::assertSame([[], false], [$left['found'], $left['broken']], "$name: çıktıda kalan");
            self::assertNull(ImageSanitizer::codeMarker($r['bytes']), $name);
            self::assertGreaterThan(0, $r['width'] * $r['height'], $name);
            $cleaned++;
        }
        // örnekler gerçekten iki yola da düşüyor mu? (biri sıfırsa bozma işe yaramıyordur)
        self::assertGreaterThan(10, $cleaned);
        self::assertGreaterThan(10, $rejected);
    }

    public function testLyingLengthsAreBrokenAndCheap(): void
    {
        $cases = [
            'JPEG bölütü dosyanın dışını gösteriyor' => ["\xFF\xD8\xFF\xE1\xFF\xFF" . str_repeat('a', 100), 'image/jpeg'],
            'JPEG bölüt uzunluğu 2\'den küçük' => ["\xFF\xD8\xFF\xE1\x00\x01abc", 'image/jpeg'],
            'PNG parçası 2 GB diyor' => ["\x89PNG\r\n\x1A\n" . pack('N', 0x7FFFFFFF) . 'tEXt' . str_repeat('a', 64), 'image/png'],
            'PNG IEND yok' => [substr(self::gd('imagepng', self::canvas()), 0, -12), 'image/png'],
            'GIF sonlandırıcısı yok' => [substr(self::gd('imagegif', self::canvas()), 0, -1), 'image/gif'],
            'GIF uzantı alt bloğu kapanmıyor' => [substr(self::gd('imagegif', self::canvas()), 0, -1) . "\x21\xFE\x7Fkısa", 'image/gif'],
            'WebP parçası 4 GB diyor' => ['RIFF' . pack('V', 100) . 'WEBPEXIF' . pack('V', 0xFFFFFFF0) . 'ab', 'image/webp'],
            'AVIF kutusu dosyanın dışını gösteriyor' => [pack('N', 32) . 'ftypavif' . str_repeat("\x00", 8) . pack('N', 0xFFFFFF) . 'meta', 'image/avif'],
            'AVIF 64 bit kutu boyu' => [pack('N', 1) . 'ftyp' . pack('J', PHP_INT_MAX), 'image/avif'],
            'AVIF ftyp ile başlamıyor' => [pack('N', 8) . 'mdat', 'image/avif'],
        ];
        foreach ($cases as $name => [$b, $type]) {
            self::assertTrue(MetaScan::scan($b, $type)['broken'], $name);
        }
        self::assertFalse(MetaScan::scan(self::gd('imagegif', self::canvas()), 'image/gif')['broken']);
        self::assertFalse(MetaScan::scan(self::gd('imagepng', self::canvas()), 'image/png')['broken']);
    }

    public function testScanIsLinearInFileSize(): void
    {
        $jpeg = self::gd('imagejpeg', self::canvas(), 80);
        $cases = [
            '8 MB kuyruk' => [$jpeg . str_repeat('A', 8 << 20), 'image/jpeg', ['comment', 'trailing']],
            '200 bin boş APP1' => ["\xFF\xD8" . str_repeat(self::seg(0xE1, 'x'), 200_000) . substr($jpeg, 2), 'image/jpeg', ['comment', 'app_data']],
            '100 bin PNG metin parçası' => [substr(self::gd('imagepng', self::canvas()), 0, -12) . str_repeat(self::chunk('tEXt', "a\x00b"), 100_000) . self::chunk('IEND', ''), 'image/png', ['text']],
            '100 bin GIF yorumu' => [substr(self::gd('imagegif', self::canvas()), 0, -1) . str_repeat("\x21\xFE\x01x\x00", 100_000) . ';', 'image/gif', ['comment']],
        ];
        foreach ($cases as $name => [$b, $type, $found]) {
            $t = hrtime(true);
            self::assertSame($found, MetaScan::scan($b, $type)['found'], $name);
            self::assertLessThan(2.0, (hrtime(true) - $t) / 1e9, "$name: tarama dosya boyuyla doğrusal olmalı");
        }
    }

    public function testPolyglotsLoseTheirSecondFile(): void
    {
        $s = new ImageSanitizer();
        $zip = "PK\x03\x04" . str_repeat('z', 40) . "PK\x05\x06" . str_repeat("\x00", 18);

        // GIFAR: geçerli GIF + sonuna eklenmiş ZIP (tarayıcı eklentilerinin JAR olarak açtığı eski hile)
        $r = $s->reencode(self::gd('imagegif', self::canvas()) . $zip, 'image/gif');
        self::assertSame(['trailing'], $r['removed']);
        self::assertStringNotContainsString('PK', $r['bytes']);

        // kodu meta veri alanına saklamak: PNG metin parçası, JPEG yorumu, WebP XMP'si
        $png = self::gd('imagepng', self::canvas());
        $at = strrpos($png, 'IEND') - 4;
        $png = substr($png, 0, $at) . self::chunk('tEXt', "c\x00" . self::PAYLOAD) . substr($png, $at);
        $jpeg = "\xFF\xD8" . self::seg(0xFE, self::PAYLOAD) . substr(self::gd('imagejpeg', self::canvas(), 80), 2);
        $webp = self::dirtyWebp();
        $webp = str_replace('XMP ' . pack('V', 4) . '<x/>', 'XMP ' . pack('V', strlen(self::PAYLOAD)) . self::PAYLOAD, $webp);
        $webp = substr_replace($webp, pack('V', strlen($webp) - 8), 4, 4);
        foreach (['image/png' => [$png, ['text']], 'image/jpeg' => [$jpeg, ['comment']], 'image/webp' => [$webp, ['gps', 'exif', 'xmp']]] as $type => [$b, $removed]) {
            self::assertStringContainsString('<?php', $b);
            $r = $s->reencode($b, $type);
            self::assertSame($removed, $r['removed'], $type);
            self::assertStringNotContainsString('<?php', $r['bytes'], $type);
        }
    }

    #[DataProvider('types')]
    public function testSecondPassHasNothingToRemove(string $type): void
    {
        $s = new ImageSanitizer();
        $first = $s->reencode(self::sample($type), $type);
        self::assertNotSame([], $first['removed']);
        $second = $s->reencode($first['bytes'], $type);
        self::assertSame([], $second['removed']);
        self::assertSame([$first['width'], $first['height']], [$second['width'], $second['height']]);
        self::assertSame(1, $second['orientation']);
    }

    public function testGifApplicationExtensions(): void
    {
        $g = substr(self::gd('imagegif', self::canvas()), 0, -1);
        $xmp = "\x21\xFF\x0BXMP DataXMP" . "\x04<x/>" . "\x00;";
        $icc = "\x21\xFF\x0BICCRGBG1012" . "\x05profl" . "\x00;";
        self::assertSame(['xmp'], MetaScan::scan($g . $xmp, 'image/gif')['found']);
        self::assertSame(['app_data'], MetaScan::scan($g . $icc, 'image/gif')['found'], 'tanınmayan uygulama uzantısı');
        $r = (new ImageSanitizer())->reencode($g . $xmp, 'image/gif');
        self::assertSame(['xmp'], $r['removed']);
        self::assertStringNotContainsString('XMP', $r['bytes']);
    }

    public function testDeclaredTypeDecidesTheOutput(): void
    {
        // İmza aşaması türü doğrular; temizleyici yine de bildirilen türde yazar, dosyanın kendi biçiminde değil
        $r = (new ImageSanitizer())->reencode(self::gd('imagepng', self::canvas(alpha: true)), 'image/jpeg');
        self::assertStringStartsWith("\xFF\xD8\xFF", $r['bytes']);
        self::assertSame([], MetaScan::scan($r['bytes'], 'image/jpeg')['found']);
    }

    #[RequiresFunction('imageavif')]
    public function testAvifMetadataIsFoundAndRemoved(): void
    {
        if (!ImageSanitizer::available('image/avif')) {
            self::markTestSkipped('GD bu sunucuda AVIF okuyup yazamıyor');
        }
        $clean = self::gd('imageavif', self::canvas(), 50, 10);
        self::assertSame([[], false], array_values(array_intersect_key(MetaScan::scan($clean, 'image/avif'), ['found' => 0, 'broken' => 0])));

        $dirty = self::dirtyAvif(self::box('uuid', str_repeat('u', 16) . '<x:xmpmeta/>') . self::PAYLOAD);
        self::assertSame(['exif', 'xmp', 'icc', 'app_data', 'trailing'], MetaScan::scan($dirty, 'image/avif')['found']);

        $r = (new ImageSanitizer())->reencode($dirty, 'image/avif');
        self::assertSame(['exif', 'xmp', 'icc', 'app_data', 'trailing'], $r['removed']);
        self::assertSame([40, 30], [$r['width'], $r['height']]);
        self::assertSame([], MetaScan::scan($r['bytes'], 'image/avif')['found']);
        self::assertStringNotContainsString('<?php', $r['bytes']);
        self::assertStringNotContainsString('xmpmeta', $r['bytes']);
    }
}
