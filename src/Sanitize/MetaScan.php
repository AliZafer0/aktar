<?php

declare(strict_types=1);

namespace Aktar\Sanitize;

/**
 * Görsel dosyasının yapısını okuyup içindeki meta veriyi listeler; hiçbir şeyi değiştirmez.
 *
 * Bulunanlar sabit anahtarlarla döner (bkz. LABELS): kullanıcıya "konum (GPS) atıldı" demek ve
 * yeniden kodlanmış çıktının gerçekten temiz olduğunu doğrulamak için. Ayrıştırıcı bozuk dosyada
 * durur, istisna atmaz: neyi okuyabildiyse onu söyler, `broken` bayrağını kaldırır.
 */
final class MetaScan
{
    public const EXIF = 'exif';
    public const GPS = 'gps';
    public const XMP = 'xmp';
    public const ICC = 'icc';
    public const IPTC = 'iptc';
    public const COMMENT = 'comment';
    public const TEXT = 'text';
    public const TIME = 'time';
    public const APP_DATA = 'app_data';
    public const TRAILING = 'trailing';

    /** Kullanıcıya gösterilecek Türkçe adlar. */
    public const LABELS = [
        self::GPS => 'konum (GPS)',
        self::EXIF => 'EXIF (fotoğraf makinesi, tarih)',
        self::XMP => 'XMP',
        self::IPTC => 'IPTC',
        self::ICC => 'renk profili',
        self::COMMENT => 'yorum',
        self::TEXT => 'metin parçaları',
        self::TIME => 'zaman damgası',
        self::APP_DATA => 'uygulama verisi',
        self::TRAILING => 'dosya sonuna eklenmiş veri',
    ];

    private function __construct()
    {
    }

    /**
     * @return array{found: list<string>, frames: int, animated: bool, broken: bool}
     */
    public static function scan(string $bytes, string $type): array
    {
        $r = match ($type) {
            'image/jpeg' => self::jpeg($bytes),
            'image/png' => self::png($bytes),
            'image/gif' => self::gif($bytes),
            'image/webp' => self::webp($bytes),
            'image/avif' => self::avif($bytes),
            default => ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => false],
        };
        // sıra LABELS'taki gibi, her anahtar bir kez
        $r['found'] = array_values(array_intersect(array_keys(self::LABELS), array_unique($r['found'])));
        return $r;
    }

    /** Bulunan anahtarları Türkçe, virgüllü bir listeye çevirir. @param list<string> $found */
    public static function describe(array $found): string
    {
        return implode(', ', array_map(static fn (string $k): string => self::LABELS[$k] ?? $k, $found));
    }

    /**
     * JPEG'den yorum (COM) bölütlerini atar. GD her JPEG'e "CREATOR: gd-jpeg" yorumu yazar.
     * Bölüt yapısı bozuksa dosyaya dokunmaz.
     */
    public static function stripJpegComments(string $bytes): string
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return $bytes;
        }
        $out = "\xFF\xD8";
        $i = 2;
        $n = strlen($bytes);
        while ($i + 4 <= $n && $bytes[$i] === "\xFF") {
            $marker = ord($bytes[$i + 1]);
            if ($marker === 0xDA) { // tarama başladı: gerisi görüntü verisi
                return $out . substr($bytes, $i);
            }
            $len = unpack('n', $bytes, $i + 2)[1];
            if ($len < 2 || $i + 2 + $len > $n) {
                return $bytes;
            }
            if ($marker !== 0xFE) {
                $out .= substr($bytes, $i, 2 + $len);
            }
            $i += 2 + $len;
        }
        return $bytes;
    }

    // ---------- JPEG ----------

    /** @return array{found: list<string>, frames: int, animated: bool, broken: bool} */
    private static function jpeg(string $b): array
    {
        $found = [];
        $n = strlen($b);
        if (!str_starts_with($b, "\xFF\xD8")) {
            return ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => true];
        }
        $i = 2;
        while ($i + 2 <= $n) { // EOI yalnız 2 bayt: döngü onu da okumalı
            if ($b[$i] !== "\xFF") {
                return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => true];
            }
            $marker = ord($b[$i + 1]);
            if ($marker === 0xFF) { // dolgu
                $i++;
                continue;
            }
            if ($marker === 0xD9) {
                $i += 2;
                break;
            }
            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $i += 2;
                continue;
            }
            if ($i + 4 > $n) {
                return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => true];
            }
            $len = unpack('n', $b, $i + 2)[1];
            if ($len < 2 || $i + 2 + $len > $n) {
                return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => true];
            }
            $data = substr($b, $i + 4, $len - 2);
            if ($marker === 0xE1 && str_starts_with($data, "Exif\x00\x00")) {
                $found[] = self::EXIF;
                if (self::tiffHasGps(substr($data, 6))) {
                    $found[] = self::GPS;
                }
            } elseif ($marker === 0xE1 && str_starts_with($data, 'http://ns.adobe.com/x')) {
                $found[] = self::XMP;
            } elseif ($marker === 0xE2 && str_starts_with($data, "ICC_PROFILE\x00")) {
                $found[] = self::ICC;
            } elseif ($marker === 0xED) {
                $found[] = self::IPTC;
            } elseif ($marker === 0xFE) {
                $found[] = self::COMMENT;
            } elseif ($marker >= 0xE1 && $marker <= 0xEF && $marker !== 0xEE) {
                // APP0 (JFIF) ve APP14 (Adobe renk dönüşümü) görüntünün kendisi için gerekli; ötekiler değil
                $found[] = self::APP_DATA;
            }
            $i += 2 + $len;
            if ($marker === 0xDA) {
                // entropi kodlu veri: bir sonraki (RST olmayan) işarete kadar
                while ($i + 1 < $n) {
                    if ($b[$i] === "\xFF") {
                        $m = ord($b[$i + 1]);
                        if ($m !== 0x00 && !($m >= 0xD0 && $m <= 0xD7)) {
                            break;
                        }
                    }
                    $i++;
                }
            }
        }
        if (self::hasTrailing($b, $i)) {
            $found[] = self::TRAILING;
        }
        return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => false];
    }

    // ---------- PNG ----------

    /** @return array{found: list<string>, frames: int, animated: bool, broken: bool} */
    private static function png(string $b): array
    {
        $found = [];
        $frames = 1;
        $animated = false;
        if (!str_starts_with($b, "\x89PNG\r\n\x1A\n")) {
            return ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => true];
        }
        $i = 8;
        $n = strlen($b);
        $ended = false;
        while ($i + 12 <= $n) {
            $len = unpack('N', $b, $i)[1];
            $type = substr($b, $i + 4, 4);
            if ($len > $n - $i - 12) {
                return ['found' => $found, 'frames' => $frames, 'animated' => $animated, 'broken' => true];
            }
            $data = substr($b, $i + 8, $len);
            switch ($type) {
                case 'tEXt':
                case 'zTXt':
                    $found[] = self::TEXT;
                    break;
                case 'iTXt':
                    $found[] = str_starts_with($data, "XML:com.adobe.xmp\x00") ? self::XMP : self::TEXT;
                    break;
                case 'eXIf':
                    $found[] = self::EXIF;
                    if (self::tiffHasGps($data)) {
                        $found[] = self::GPS;
                    }
                    break;
                case 'iCCP':
                    $found[] = self::ICC;
                    break;
                case 'tIME':
                    $found[] = self::TIME;
                    break;
                case 'acTL':
                    $animated = true;
                    $frames = max(1, unpack('N', $data)[1] ?? 1);
                    break;
            }
            $i += 12 + $len;
            if ($type === 'IEND') {
                $ended = true;
                break;
            }
        }
        if (self::hasTrailing($b, $i)) {
            $found[] = self::TRAILING;
        }
        // IEND'e varmadan biten dosya kesiktir ya da bir parçanın uzunluğu dosyanın dışını gösteriyordur
        return ['found' => $found, 'frames' => $frames, 'animated' => $animated, 'broken' => !$ended];
    }

    // ---------- GIF ----------

    /** @return array{found: list<string>, frames: int, animated: bool, broken: bool} */
    private static function gif(string $b): array
    {
        $found = [];
        $frames = 0;
        if (!preg_match('/^GIF8[79]a/', $b) || strlen($b) < 13) {
            return ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => true];
        }
        $n = strlen($b);
        $flags = ord($b[10]);
        $i = 13 + (($flags & 0x80) ? 3 * (2 << ($flags & 7)) : 0);
        $ended = false;
        while ($i < $n) {
            $c = $b[$i];
            if ($c === "\x3B") {
                $i++;
                $ended = true;
                break;
            }
            if ($c === "\x21") { // uzantı
                if ($i + 2 > $n) {
                    return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $frames > 1, 'broken' => true];
                }
                $label = ord($b[$i + 1]);
                $i += 2;
                $first = true;
                while ($i < $n) {
                    $size = ord($b[$i]);
                    if ($size === 0) {
                        $i++;
                        break;
                    }
                    if ($first && $label === 0xFF) {
                        $id = substr($b, $i + 1, 11);
                        if ($id === 'XMP DataXMP') {
                            $found[] = self::XMP;
                        } elseif ($id !== 'NETSCAPE2.0' && $id !== 'ANIMEXTS1.0') {
                            $found[] = self::APP_DATA;
                        }
                    }
                    $first = false;
                    $i += 1 + $size;
                }
                if ($label === 0xFE) {
                    $found[] = self::COMMENT;
                }
                continue;
            }
            if ($c === "\x2C") { // görüntü
                if ($i + 10 > $n) {
                    return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $frames > 1, 'broken' => true];
                }
                $frames++;
                $lf = ord($b[$i + 9]);
                $i += 10 + (($lf & 0x80) ? 3 * (2 << ($lf & 7)) : 0) + 1; // + LZW en küçük kod boyu
                while ($i < $n) {
                    $size = ord($b[$i]);
                    $i += 1 + $size;
                    if ($size === 0) {
                        break;
                    }
                }
                continue;
            }
            return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $frames > 1, 'broken' => true];
        }
        if (self::hasTrailing($b, $i)) {
            $found[] = self::TRAILING;
        }
        // sonlandırıcı (;) yoksa dosya kesiktir
        return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $frames > 1, 'broken' => !$ended];
    }

    // ---------- AVIF (ISOBMFF) ----------

    /** Bilinen, meta veri taşımayan üst düzey kutular. */
    private const AVIF_TOP = ['ftyp', 'meta', 'mdat', 'free', 'skip', 'moov', 'moof', 'mfra', 'styp', 'sidx'];

    /**
     * AVIF bir ISOBMFF kutu ağacıdır. EXIF ve XMP, `meta/iinf` içinde öge olarak tanımlanır
     * (öge türü `Exif`, ya da `mime` + `application/rdf+xml`); verileri `mdat`'tadır.
     * Gömülü renk profili `meta/iprp/ipco/colr` kutusunda `prof` / `rICC` türüyle durur.
     * EXIF verisinin yeri `iloc` ile çözülmediği için GPS ayrıca işaretlenmez; EXIF'le birlikte atılır.
     *
     * @return array{found: list<string>, frames: int, animated: bool, broken: bool}
     */
    private static function avif(string $b): array
    {
        $found = [];
        $n = strlen($b);
        $i = 0;
        $seen = [];
        while ($i < $n) {
            $box = self::box($b, $i, $n);
            if ($box === null) {
                // Kutu olarak okunamayan kalan: ftyp/meta/mdat görüldüyse sona eklenmiş veri, görülmediyse bozuk dosya
                if (isset($seen['ftyp'], $seen['meta'], $seen['mdat'])) {
                    if (self::hasTrailing($b, $i)) {
                        $found[] = self::TRAILING;
                    }
                    return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => false];
                }
                return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => true];
            }
            [$type, $start, $end] = $box;
            if ($i === 0 && $type !== 'ftyp') {
                return ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => true];
            }
            $seen[$type] = true;
            if ($type === 'meta') {
                array_push($found, ...self::avifMeta($b, $start + 4, $end)); // FullBox: sürüm + bayraklar
            } elseif (!in_array($type, self::AVIF_TOP, true)) {
                $found[] = self::APP_DATA; // uuid ve tanınmayan kutular (XMP bazen uuid içinde gelir)
            }
            $i = $end;
        }
        return ['found' => $found, 'frames' => 1, 'animated' => false, 'broken' => !isset($seen['ftyp'], $seen['mdat'])];
    }

    /** @return list<string> */
    private static function avifMeta(string $b, int $i, int $end): array
    {
        $found = [];
        while ($i < $end) {
            $box = self::box($b, $i, $end);
            if ($box === null) {
                break;
            }
            [$type, $start, $stop] = $box;
            if ($type === 'iinf' && $start + 4 <= $stop) {
                $v = ord($b[$start]);
                $j = $start + 4 + ($v === 0 ? 2 : 4); // giriş sayısı
                while ($j < $stop && ($infe = self::box($b, $j, $stop)) !== null) {
                    [$t, $s, $e] = $infe;
                    if ($t === 'infe' && $s + 4 <= $e) {
                        $iv = ord($b[$s]);
                        if ($iv >= 2) {
                            $k = $s + 4 + ($iv === 2 ? 2 : 4) + 2; // item_ID + protection_index
                            $itemType = substr($b, $k, 4);
                            if ($itemType === 'Exif') {
                                $found[] = self::EXIF;
                            } elseif ($itemType === 'mime') {
                                $rest = substr($b, $k + 4, $e - $k - 4);
                                $parts = explode("\x00", $rest);
                                $mime = strtolower($parts[1] ?? '');
                                $found[] = str_contains($mime, 'rdf+xml') || str_contains($mime, 'xmp') ? self::XMP : self::APP_DATA;
                            }
                        }
                    }
                    $j = $e;
                }
            } elseif ($type === 'iprp' || $type === 'ipco') {
                array_push($found, ...self::avifMeta($b, $start, $stop));
            } elseif ($type === 'colr' && in_array(substr($b, $start, 4), ['prof', 'rICC'], true)) {
                $found[] = self::ICC;
            }
            $i = $stop;
        }
        return $found;
    }

    /**
     * $i'deki kutunun türü, gövde başı ve sonu; kutu [$i, $limit) içine sığmıyorsa ya da türü yazdırılabilir değilse null.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    private static function box(string $b, int $i, int $limit): ?array
    {
        if ($i + 8 > $limit) {
            return null;
        }
        $size = unpack('N', $b, $i)[1];
        $type = substr($b, $i + 4, 4);
        if (!preg_match('/^[\x20-\x7E]{4}$/', $type)) {
            return null;
        }
        $head = 8;
        if ($size === 1) {
            if ($i + 16 > $limit) {
                return null;
            }
            $big = unpack('J', $b, $i + 8)[1];
            $size = $big;
            $head = 16;
        } elseif ($size === 0) {
            $size = $limit - $i; // dosya sonuna kadar
        }
        if ($size < $head || $size > $limit - $i) {
            return null;
        }
        return [$type, $i + $head, $i + $size];
    }

    // ---------- WebP ----------

    /** @return array{found: list<string>, frames: int, animated: bool, broken: bool} */
    private static function webp(string $b): array
    {
        $found = [];
        $frames = 0;
        $animated = false;
        if (strlen($b) < 12 || !str_starts_with($b, 'RIFF') || substr($b, 8, 4) !== 'WEBP') {
            return ['found' => [], 'frames' => 1, 'animated' => false, 'broken' => true];
        }
        $end = min(strlen($b), 8 + unpack('V', $b, 4)[1]);
        $i = 12;
        while ($i + 8 <= $end) {
            $type = substr($b, $i, 4);
            $len = unpack('V', $b, $i + 4)[1];
            if ($len > $end - $i - 8) {
                return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $animated, 'broken' => true];
            }
            $data = substr($b, $i + 8, $len);
            switch ($type) {
                case 'EXIF':
                    $found[] = self::EXIF;
                    if (self::tiffHasGps(str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data)) {
                        $found[] = self::GPS;
                    }
                    break;
                case 'XMP ':
                    $found[] = self::XMP;
                    break;
                case 'ICCP':
                    $found[] = self::ICC;
                    break;
                case 'ANIM':
                    $animated = true;
                    break;
                case 'ANMF':
                    $frames++;
                    break;
            }
            $i += 8 + $len + ($len & 1); // tek uzunluklu parçalar bir bayt dolgu alır
        }
        if (self::hasTrailing($b, $end)) {
            $found[] = self::TRAILING;
        }
        return ['found' => $found, 'frames' => max(1, $frames), 'animated' => $animated || $frames > 1, 'broken' => false];
    }

    // ---------- yön ----------

    /**
     * EXIF yön etiketi (0x0112): 1 olduğu gibi, 2 yatay ayna, 3 180°, 4 dikey ayna, 5 köşegen ayna,
     * 6 saat yönünde 90°, 7 ters köşegen ayna, 8 saatin tersine 90°. EXIF yoksa ya da değer geçersizse 1.
     */
    public static function orientation(string $bytes, string $type): int
    {
        $tiff = self::exifPayload($bytes, $type);
        if ($tiff === null || strlen($tiff) < 8) {
            return 1;
        }
        $le = substr($tiff, 0, 2) === 'II';
        if (!$le && substr($tiff, 0, 2) !== 'MM') {
            return 1;
        }
        $u16 = static fn (int $o): int => unpack($le ? 'v' : 'n', $tiff, $o)[1];
        $ifd = unpack($le ? 'V' : 'N', $tiff, 4)[1];
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = $u16($ifd);
        for ($k = 0; $k < $count; $k++) {
            $o = $ifd + 2 + 12 * $k;
            if ($o + 12 > strlen($tiff)) {
                return 1;
            }
            // SHORT (tür 3), tek değer: değer alanının ilk iki baytında
            if ($u16($o) === 0x0112 && $u16($o + 2) === 3) {
                $v = $u16($o + 8);
                return $v >= 1 && $v <= 8 ? $v : 1;
            }
        }
        return 1;
    }

    /** İlk EXIF bloğunun TIFF gövdesi (başlıksız) ya da null. */
    private static function exifPayload(string $b, string $type): ?string
    {
        $n = strlen($b);
        if ($type === 'image/jpeg' && str_starts_with($b, "\xFF\xD8")) {
            $i = 2;
            while ($i + 4 <= $n && $b[$i] === "\xFF") {
                $m = ord($b[$i + 1]);
                if ($m === 0xDA || $m === 0xD9) {
                    break;
                }
                if ($m === 0xFF) {
                    $i++;
                    continue;
                }
                $len = unpack('n', $b, $i + 2)[1];
                if ($len < 2 || $i + 2 + $len > $n) {
                    break;
                }
                if ($m === 0xE1 && substr($b, $i + 4, 6) === "Exif\x00\x00") {
                    return substr($b, $i + 10, $len - 8);
                }
                $i += 2 + $len;
            }
            return null;
        }
        if ($type === 'image/png' && str_starts_with($b, "\x89PNG\r\n\x1A\n")) {
            $i = 8;
            while ($i + 8 <= $n) {
                $len = unpack('N', $b, $i)[1];
                $t = substr($b, $i + 4, 4);
                if ($t === 'IDAT' || $t === 'IEND' || $i + 12 + $len > $n) {
                    return null; // eXIf, IDAT'tan önce gelmeli
                }
                if ($t === 'eXIf') {
                    return substr($b, $i + 8, $len);
                }
                $i += 12 + $len;
            }
            return null;
        }
        if ($type === 'image/webp' && $n >= 12 && str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') {
            $end = min($n, 8 + unpack('V', $b, 4)[1]);
            $i = 12;
            while ($i + 8 <= $end) {
                $len = unpack('V', $b, $i + 4)[1];
                if ($len > $end - $i - 8) {
                    return null;
                }
                if (substr($b, $i, 4) === 'EXIF') {
                    $d = substr($b, $i + 8, $len);
                    return str_starts_with($d, "Exif\x00\x00") ? substr($d, 6) : $d;
                }
                $i += 8 + $len + ($len & 1);
            }
        }
        return null;
    }

    // ---------- yardımcılar ----------

    /** TIFF başlıklı EXIF verisinin ilk dizininde GPS göstergesi (0x8825) var mı? */
    private static function tiffHasGps(string $t): bool
    {
        if (strlen($t) < 8) {
            return false;
        }
        $le = substr($t, 0, 2) === 'II';
        if (!$le && substr($t, 0, 2) !== 'MM') {
            return false;
        }
        $u16 = static fn (int $o): int => unpack($le ? 'v' : 'n', $t, $o)[1];
        $u32 = static fn (int $o): int => unpack($le ? 'V' : 'N', $t, $o)[1];
        $ifd = $u32(4);
        if ($ifd + 2 > strlen($t)) {
            return false;
        }
        $count = $u16($ifd);
        for ($k = 0; $k < $count; $k++) {
            $o = $ifd + 2 + 12 * $k;
            if ($o + 12 > strlen($t)) {
                return false;
            }
            if ($u16($o) === 0x8825) {
                return true;
            }
        }
        return false;
    }

    /** Biçimin bitiş işaretinden sonra anlamlı bayt var mı? (Bazı programların bıraktığı sıfır dolgu sayılmaz.) */
    private static function hasTrailing(string $b, int $from): bool
    {
        return $from < strlen($b) && trim(substr($b, $from), "\x00") !== '';
    }
}
