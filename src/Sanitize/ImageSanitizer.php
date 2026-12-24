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
    ];

    /** @var array{jpeg_quality: int, webp_quality: int, avif_quality: int, png_level: int, animated: string} */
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
     * @return array{bytes: string, width: int, height: int, removed: list<string>, frames: int, first_frame_only: bool}
     * @throws RejectedException görsel okunamadı ya da hareketli görsel kabul edilmiyor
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
        ];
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
