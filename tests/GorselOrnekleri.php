<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Exception\RejectedException;

/**
 * Görsel testlerinin ortak örnekleri: GD ile üretilen görsellere elle meta veri bölütleri eklenir
 * (depoda ikili dosya yok).
 */
trait GorselOrnekleri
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

    /** ISOBMFF kutusu. */
    private static function box(string $type, string $body): string
    {
        return pack('N', 8 + strlen($body)) . $type . $body;
    }

    /**
     * GD'nin AVIF'ine EXIF ve XMP ögeleri, gömülü ICC profili ve isteğe bağlı bir uuid kutusu ekler.
     * Ögeler mdat'tan önceki meta kutusunu büyüttüğü için iloc'taki göreli konumlar da kaydırılır;
     * GD dosyayı yine çözebilir.
     */
    private static function dirtyAvif(string $after = ''): string
    {
        $a = self::gd('imageavif', self::canvas(), 50, 10);
        $metaAt = unpack('N', $a, 0)[1];
        $metaLen = unpack('N', $a, $metaAt)[1];
        $meta = substr($a, $metaAt + 12, $metaLen - 12);
        $children = [];
        for ($i = 0; $i < strlen($meta);) {
            $len = unpack('N', $meta, $i)[1];
            $children[substr($meta, $i + 4, 4)] = substr($meta, $i + 8, $len - 8);
            $i += $len;
        }
        $infe = fn (int $id, string $type, string $rest = '') => self::box('infe', "\x02\x00\x00\x00" . pack('n', $id) . "\x00\x00" . $type . $rest);
        $iinf = $children['iinf'];
        $count = unpack('n', $iinf, 4)[1];
        $children['iinf'] = substr($iinf, 0, 4) . pack('n', $count + 2) . substr($iinf, 6)
            . $infe(2, 'Exif', "\x00") . $infe(3, 'mime', "\x00application/rdf+xml\x00");
        $ipco = substr($children['iprp'], 8, unpack('N', $children['iprp'], 0)[1] - 8) . self::box('colr', 'prof' . str_repeat('p', 40));
        $children['iprp'] = self::box('ipco', $ipco) . substr($children['iprp'], unpack('N', $children['iprp'], 0)[1]);
        $body = '';
        foreach ($children as $t => $c) {
            $body .= self::box($t, $c);
        }
        $newMeta = self::box('meta', "\x00\x00\x00\x00" . $body);
        $delta = strlen($newMeta) - $metaLen;
        // iloc v0, offset_size 4, base_offset_size 0: tek ögenin tek kapsamı
        $iloc = strpos($newMeta, 'iloc') - 4;
        self::assertSame("\x44\x00", substr($newMeta, $iloc + 12, 2), 'GD iloc düzeni değişmiş');
        $off = $iloc + 16 + 6;
        $newMeta = substr_replace($newMeta, pack('N', unpack('N', $newMeta, $off)[1] + $delta), $off, 4);
        return substr($a, 0, $metaAt) . $newMeta . substr($a, $metaAt + $metaLen) . $after;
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
