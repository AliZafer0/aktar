<?php

declare(strict_types=1);

namespace Aktar\Sanitize;

use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;

/**
 * Görseli GD ile çözüp aynı biçimde yeniden kodlar. Çıktıda yalnız pikseller kalır:
 * EXIF (konum dahil), XMP, IPTC, renk profili, yorumlar, metin parçaları ve dosyanın sonuna
 * eklenmiş her şey (görsel + PHP, görsel + ZIP gibi çok kimlikli dosyalar) atılır.
 *
 * Çıktı yeniden taranır; içinde yine de meta veri bulunursa dosya alınmaz (sessizce sızdırmaktansa).
 */
final class ImageSanitizer
{
    /** Yeniden kodlanabilen türler ve GD'de gereken okuma/yazma işlevleri. */
    public const TYPES = [
        'image/jpeg' => ['imagecreatefromstring', 'imagejpeg'],
        'image/png' => ['imagecreatefromstring', 'imagepng'],
        'image/gif' => ['imagecreatefromstring', 'imagegif'],
        'image/webp' => ['imagecreatefromstring', 'imagewebp'],
        'image/bmp' => ['imagecreatefromstring', 'imagebmp'],
        'image/x-ms-bmp' => ['imagecreatefromstring', 'imagebmp'],
        'image/avif' => ['imagecreatefromavif', 'imageavif'],
    ];

    public const DEFAULTS = [
        'jpeg_quality' => 90,
        'webp_quality' => 90,
        'avif_quality' => 70,
        'png_level' => 6,
        /** Hareketli GIF/PNG: "first_frame" yalnız ilk kareyi alır, "reject" dosyayı reddeder. Hareketli WebP'yi GD okuyamaz, hep reddedilir. */
        'animated' => 'first_frame',
        /**
         * Piksel bombası sınırı: çözmeden önce başlıktan okunan en × boy. Küçük bir dosya (ör. 50 KB'lık tek renk
         * PNG) 50 000 × 50 000 piksel olabilir; GD onu açmaya kalkarsa piksel başına 4 bayt, 10 GB bellek ister.
         */
        'max_pixels' => 40_000_000,
        /** Bir kenarın en çok uzunluğu (piksel). */
        'max_side' => 16_384,
        /** EXIF yönünü piksellere uygula (meta veri atılınca görüntüleyici artık döndüremez). */
        'orient' => true,
    ];

    /** Yön değerinin Türkçe açıklaması. */
    public const ORIENTATION = [
        2 => 'yatay aynalandı',
        3 => '180° döndürüldü',
        4 => 'dikey aynalandı',
        5 => 'köşegen boyunca aynalandı',
        6 => 'saat yönünde 90° döndürüldü',
        7 => 'ters köşegen boyunca aynalandı',
        8 => 'saatin tersine 90° döndürüldü',
    ];

    /** @var array{jpeg_quality: int, webp_quality: int, avif_quality: int, png_level: int, animated: string, max_pixels: int, max_side: int, orient: bool} */
    private array $o;

    /** @param array<string, mixed> $options DEFAULTS'taki anahtarlar */
    public function __construct(array $options = [])
    {
        if (!extension_loaded('gd')) {
            throw new ConfigurationException('Görsel temizleme için PHP\'nin GD eklentisi (ext-gd) gerekli.');
        }
        $unknown = array_diff(array_keys($options), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw new ConfigurationException('Görsel temizleme: bilinmeyen ayar: ' . implode(', ', $unknown));
        }
        $o = $options + self::DEFAULTS;
        foreach (['jpeg_quality', 'webp_quality', 'avif_quality'] as $k) {
            if (!is_int($o[$k]) || $o[$k] < 1 || $o[$k] > 100) {
                throw new ConfigurationException("Görsel temizleme: $k 1 ile 100 arasında bir tam sayı olmalı.");
            }
        }
        if (!is_int($o['png_level']) || $o['png_level'] < 0 || $o['png_level'] > 9) {
            throw new ConfigurationException('Görsel temizleme: png_level 0 ile 9 arasında bir tam sayı olmalı.');
        }
        if (!in_array($o['animated'], ['first_frame', 'reject'], true)) {
            throw new ConfigurationException('Görsel temizleme: animated "first_frame" ya da "reject" olmalı.');
        }
        foreach (['max_pixels', 'max_side'] as $k) {
            if (!is_int($o[$k]) || $o[$k] < 1) {
                throw new ConfigurationException("Görsel temizleme: $k pozitif bir tam sayı olmalı.");
            }
        }
        if (!is_bool($o['orient'])) {
            throw new ConfigurationException('Görsel temizleme: orient true ya da false olmalı.');
        }
        $this->o = $o;
    }

    public static function supports(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /** Bu sunucunun GD'si türü okuyup yazabiliyor mu? */
    public static function available(string $type): bool
    {
        if (!isset(self::TYPES[$type]) || !extension_loaded('gd')) {
            return false;
        }
        [$read, $write] = self::TYPES[$type];
        $info = gd_info();
        $flag = match ($type) {
            'image/jpeg' => $info['JPEG Support'] ?? false,
            'image/png' => $info['PNG Support'] ?? false,
            'image/gif' => ($info['GIF Read Support'] ?? false) && ($info['GIF Create Support'] ?? false),
            'image/webp' => $info['WebP Support'] ?? false,
            'image/bmp', 'image/x-ms-bmp' => $info['BMP Support'] ?? false,
            'image/avif' => $info['AVIF Support'] ?? false,
        };
        return $flag && function_exists($read) && function_exists($write);
    }

    /**
     * @return array{bytes: string, width: int, height: int, removed: list<string>, frames: int, first_frame_only: bool, orientation: int}
     * @throws RejectedException görsel okunamadı, çok büyük ya da hareketli görsel kabul edilmiyor
     * @throws ConfigurationException bu GD türü desteklemiyor
     */
    public function reencode(string $bytes, string $type, string $clientName = ''): array
    {
        if (!self::supports($type)) {
            throw new ConfigurationException("Görsel temizleme $type türünü desteklemiyor.");
        }
        if (!self::available($type)) {
            throw new ConfigurationException("Bu sunucudaki GD $type okuyup yazamıyor; türü izin listesinden çıkar ya da GD'yi bu destekle kur.");
        }
        $scan = MetaScan::scan($bytes, $type);
        if ($scan['animated'] && ($type === 'image/webp' || $this->o['animated'] === 'reject')) {
            throw new RejectedException(
                RejectedException::IMAGE_ANIMATED,
                'Hareketli görseller alınmıyor. Tek kareli bir görsel yükle.',
                $clientName,
                sprintf('%s, %d kare', $type, $scan['frames']),
            );
        }

        $orientation = $this->o['orient'] ? MetaScan::orientation($bytes, $type) : 1;
        $this->guardSize($bytes, $type, $clientName, $orientation !== 1);

        $im = $this->decode($bytes, $type);
        if ($im === false) {
            throw new RejectedException(
                RejectedException::IMAGE_UNREADABLE,
                'Görsel açılamadı; dosya bozuk olabilir. Bir görsel programında açıp yeniden kaydettikten sonra yükle.',
                $clientName,
                "GD $type çözemedi",
            );
        }
        try {
            $im = self::orient($im, $orientation);
            $w = imagesx($im);
            $h = imagesy($im);
            $out = $this->encode($im, $type);
        } finally {
            imagedestroy($im);
        }
        if ($out === '') {
            throw new \RuntimeException("GD $type yazamadı");
        }
        if ($type === 'image/jpeg') {
            $out = MetaScan::stripJpegComments($out);
        }
        // Piksel verisi, sıkıştırılmış çıktıda PHP kodu oluşacak biçimde hazırlanabilir ("PNG IDAT içinde PHP").
        // İmza taraması özgün dosyaya yapıldı; yeniden kodlanmış çıktı da taranır.
        $marker = self::codeMarker($out);
        if ($marker !== null) {
            throw new RejectedException(
                RejectedException::SIGNATURE_EXECUTABLE,
                'Görselin içinde sunucuda çalışabilecek kod oluşuyor. Güvenlik nedeniyle alınmıyor.',
                $clientName,
                "yeniden kodlanan $type çıktısında $marker",
            );
        }
        $left = MetaScan::scan($out, $type);
        if ($left['found'] !== [] || $left['broken']) {
            // olmaması gerekir; olursa dosyayı meta veriyle saklamaktansa sunucu hatası say
            throw new \RuntimeException('yeniden kodlanan görselde kalan: ' . implode(', ', $left['found']) . ($left['broken'] ? ' (yapı bozuk)' : ''));
        }
        return [
            'bytes' => $out,
            'width' => $w,
            'height' => $h,
            'removed' => $scan['found'],
            'frames' => $scan['frames'],
            'first_frame_only' => $scan['animated'],
            'orientation' => $orientation,
        ];
    }

    /**
     * Çözmeden önce boyut denetimi: başlıktaki en ve boy sınırları aşıyor mu, bu süreçte açmaya bellek yeter mi?
     *
     * @throws RejectedException
     */
    private function guardSize(string $bytes, string $type, string $clientName, bool $rotate): void
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new RejectedException(
                RejectedException::IMAGE_UNREADABLE,
                'Görsel açılamadı; dosya bozuk olabilir. Bir görsel programında açıp yeniden kaydettikten sonra yükle.',
                $clientName,
                "$type başlığında boyut okunamadı",
            );
        }
        [$w, $h] = $info;
        $px = $w * $h;
        $tooBig = $w > $this->o['max_side'] || $h > $this->o['max_side'] || $px > $this->o['max_pixels'];
        // GD gerçek renkli görselde piksel başına 4 bayt tutar; döndürmede bir kopya daha
        $need = $px * 4 * ($rotate ? 2 : 1) + 2 * strlen($bytes) + 4 * 1024 * 1024;
        $free = self::freeMemory();
        if (!$tooBig && $free !== null && $need > $free) {
            $tooBig = true;
        }
        if ($tooBig) {
            throw new RejectedException(
                RejectedException::IMAGE_TOO_LARGE,
                sprintf(
                    'Görsel çok büyük: %d × %d piksel. En çok %s piksel ve kenarı en çok %d piksel olan görseller alınıyor; küçültüp yeniden yükle.',
                    $w,
                    $h,
                    self::megapixels(min($this->o['max_pixels'], $free === null ? PHP_INT_MAX : intdiv(max(0, $free - 4 * 1024 * 1024), 4 * ($rotate ? 2 : 1)))),
                    $this->o['max_side'],
                ),
                $clientName,
                sprintf('%d×%d, gereken ~%d MB, boş %s', $w, $h, intdiv($need, 1024 * 1024), $free === null ? 'sınırsız' : intdiv($free, 1024 * 1024) . ' MB'),
            );
        }
    }

    /** Baytlarda PHP açılış etiketi ya da phar kökü var mı (büyük/küçük harf duyarsız)? Bulunan dizi ya da null. */
    public static function codeMarker(string $bytes): ?string
    {
        foreach (['<?php', '__halt_compiler'] as $needle) {
            if (stripos($bytes, $needle) !== false) {
                return $needle;
            }
        }
        return null;
    }

    private static function megapixels(int $px): string
    {
        return $px >= 1_000_000 ? str_replace('.', ',', (string) round($px / 1_000_000, 1)) . ' milyon' : number_format($px, 0, ',', '.');
    }

    /** memory_limit'ten kalan bayt; sınır yoksa null. */
    private static function freeMemory(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $n = (int) $limit;
        $n *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        return $n <= 0 ? null : max(0, $n - memory_get_usage(true));
    }

    /** EXIF yönünü piksellere uygular; gerekirse yeni bir görsel döner (eskisini yok eder). */
    private static function orient(\GdImage $im, int $o): \GdImage
    {
        if ($o === 1) {
            return $im;
        }
        if ($o === 2 || $o === 4) {
            imageflip($im, $o === 2 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
            return $im;
        }
        if (!imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }
        imagealphablending($im, false);
        imagesavealpha($im, true);
        // imagerotate açıyı saatin tersine alır
        $angle = match ($o) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
        };
        $bg = imagecolorallocatealpha($im, 0, 0, 0, 127);
        $r = imagerotate($im, $angle, $bg === false ? 0 : $bg);
        if ($r === false) {
            throw new \RuntimeException('görsel döndürülemedi');
        }
        imagedestroy($im);
        if ($o === 5 || $o === 7) {
            imageflip($r, IMG_FLIP_HORIZONTAL);
        }
        imagealphablending($r, false);
        imagesavealpha($r, true);
        return $r;
    }

    /** @return \GdImage|false */
    private function decode(string $bytes, string $type)
    {
        if ($type === 'image/avif') {
            // GD'nin AVIF okuyucusu dizgiden okuyamaz
            $tmp = tempnam(sys_get_temp_dir(), 'aktar-avif-');
            if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
                throw new \RuntimeException('geçici dosya yazılamadı');
            }
            try {
                return @imagecreatefromavif($tmp);
            } finally {
                @unlink($tmp);
            }
        }
        return @imagecreatefromstring($bytes);
    }

    private function encode(\GdImage $im, string $type): string
    {
        $alpha = in_array($type, ['image/png', 'image/webp', 'image/avif'], true);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
        }
        if ($type === 'image/jpeg') {
            imageinterlace($im, true); // aşamalı JPEG: yavaş bağlantıda önce bulanık görünür
        }
        ob_start();
        try {
            $ok = match ($type) {
                'image/jpeg' => imagejpeg($im, null, $this->o['jpeg_quality']),
                'image/png' => imagepng($im, null, $this->o['png_level']),
                'image/gif' => imagegif($im),
                'image/webp' => imagewebp($im, null, $this->o['webp_quality']),
                'image/bmp', 'image/x-ms-bmp' => imagebmp($im, null, true),
                'image/avif' => imageavif($im, null, $this->o['avif_quality']),
            };
        } finally {
            $out = (string) ob_get_clean();
        }
        return $ok ? $out : '';
    }
}
