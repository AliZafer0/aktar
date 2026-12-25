<?php

declare(strict_types=1);

namespace Aktar\Inspect;

use Aktar\Exception\ConfigurationException;
use Aktar\Exception\RejectedException;
use Aktar\Support\ClientName;

/**
 * İmza denetimi: dosyanın gerçek türü uzantısına değil, içeriğine (`finfo`, libmagic) göre belirlenir ve
 * uzantıyla karşılaştırılır. Uzantı denetiminden (Extension::check) SONRA, karantinadaki dosya üzerinde
 * çalıştırılır.
 *
 * Kurallar:
 * - Her uzantının kabul edilen MIME türleri TYPES tablosundadır. İçerik bu türlerden biri değilse dosya
 *   reddedilir. İçerik izinli başka bir türse ("foto.jpg" ama içi PNG) mesaj doğru uzantıyı önerir.
 * - Uzantıdan bağımsız olarak çalıştırılabilir içerik (PHP, kabuk betiği, ELF, Windows programı) her
 *   zaman reddedilir; ".txt" adlı bir PHP betiği de içeri giremez.
 * - Metin türlerinde (txt, csv, json, md…) içerik baştan sona PHP açılış etiketi için taranır: libmagic
 *   yalnız dosyanın başına bakar, "Merhaba\n<?php system(...)" onun için düz metindir.
 * - Çok kimlikli (polyglot) dosyalar: geçerli bir GIF/JPEG/PNG/PDF başlığının ardına, EXIF yorumuna ya da
 *   bir PNG metin parçasına gizlenmiş PHP. İmzadan geçerler, çünkü başlık gerçektir. Bu yüzden her dosya,
 *   türü ne olursa olsun, `<?php` ve `__halt_compiler` (phar arşivi kökü) için baştan sona taranır.
 *   İkili dosyalarda kısa etiket `<?=` aranmaz: üç baytlık dizi büyük bir JPEG'de rastlantıyla çıkabilir,
 *   beş baytlık `<?php`in rastlantıyla çıkması ise pratikte olanaksızdır. BİLİNEN SINIR: bu yüzden `<?=`
 *   ile gizlenmiş kod ikili dosyada yakalanmaz; kesin çözüm görselin yeniden kodlanmasıdır.
 * - Tabloda olmayan bir uzantıya izin verilmişse ayar hatasıdır: `$extraTypes` ile türü bildir.
 *
 * Bu denetim "içeriği şu türe benziyor" der, "zararsız" demez. PHP dışı yükler (SVG'de betik, PDF'de
 * JavaScript, arşivin içindeki dosyalar) burada aranmaz; onlar ileriki adımların (HTML/PDF denetimi,
 * görsellerin yeniden kodlanması, ClamAV) işidir. Sıkıştırılmış içerik (zip, gz, PDF akışları) açılmaz.
 */
final class Signature
{
    /** @var array<string, list<string>> uzantı → kabul edilen MIME türleri */
    public const TYPES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp'],
        'svg' => ['image/svg+xml'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'md' => ['text/plain', 'text/markdown'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'json' => ['application/json', 'text/plain'],
        'xml' => ['text/xml', 'application/xml'],
        // libmagic başında <html>, <!DOCTYPE> gibi bir işaret olmayan parçayı düz metin sayar
        'html' => ['text/html', 'text/plain'],
        'htm' => ['text/html', 'text/plain'],
        'zip' => ['application/zip'],
        'gz' => ['application/gzip', 'application/x-gzip'],
        'tar' => ['application/x-tar'],
        'mp3' => ['audio/mpeg'],
        'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'mp4' => ['video/mp4'],
        'webm' => ['video/webm'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text'],
    ];

    /** Uzantısı ne olursa olsun alınmayan içerik türleri. */
    public const EXECUTABLE_TYPES = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php',
        'text/x-shellscript', 'application/x-sh', 'text/x-perl', 'text/x-python', 'text/x-script.python', 'text/x-ruby',
        'application/x-executable', 'application/x-pie-executable', 'application/x-sharedlib', 'application/x-elf',
        'application/x-dosexec', 'application/x-msdownload', 'application/vnd.microsoft.portable-executable',
        'application/x-mach-binary', 'application/java-archive', 'application/x-java-applet',
    ];

    /** Baştan sona PHP etiketi aranan metin uzantıları. */
    private const TEXT_EXTENSIONS = ['txt', 'md', 'csv', 'json', 'xml', 'svg', 'html', 'htm'];

    /** Mesajda gösterilen tür adları. */
    private const LABELS = [
        'image/jpeg' => 'JPEG görseli', 'image/png' => 'PNG görseli', 'image/gif' => 'GIF görseli', 'image/webp' => 'WebP görseli',
        'image/avif' => 'AVIF görseli', 'image/svg+xml' => 'SVG çizimi', 'application/pdf' => 'PDF belgesi',
        'text/plain' => 'düz metin', 'text/csv' => 'CSV tablosu', 'application/json' => 'JSON verisi', 'text/html' => 'HTML sayfası',
        'application/zip' => 'ZIP arşivi', 'application/gzip' => 'gzip arşivi', 'application/x-tar' => 'tar arşivi',
        'audio/mpeg' => 'MP3 sesi', 'video/mp4' => 'MP4 videosu', 'application/octet-stream' => 'tanınmayan ikili veri',
    ];

    private function __construct()
    {
    }

    /** İçeriğin MIME türü (libmagic). Okunamazsa null. */
    public static function detect(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($type) && $type !== '' ? strtolower($type) : null;
    }

    /**
     * Karantinadaki dosyanın içeriğini uzantısıyla karşılaştırır; uyuyorsa algılanan MIME türünü döner.
     *
     * @param string $extension Extension::check'in döndürdüğü uzantı
     * @param array<string, list<string>> $extraTypes TYPES'ta olmayan ya da genişletilmek istenen uzantılar
     * @throws RejectedException içerik uzantıyla uyuşmuyor ya da çalıştırılabilir
     * @throws ConfigurationException uzantının türü bilinmiyor
     */
    public static function check(string $path, string $extension, string $clientName = '', array $extraTypes = []): string
    {
        $ext = strtolower($extension);
        $name = $clientName === '' ? null : ClientName::clean($clientName);
        $accepted = array_values(array_unique(array_map('strtolower', [...(self::TYPES[$ext] ?? []), ...($extraTypes[$ext] ?? [])])));
        if ($accepted === []) {
            throw new ConfigurationException("“.{$ext}” uzantısının içerik türü bilinmiyor; Signature::check'e \$extraTypes ile bildir.");
        }

        $type = self::detect($path);
        if ($type === null) {
            throw new RejectedException(RejectedException::SERVER_ERROR, 'Sunucu dosyayı şu an denetleyemiyor. Biraz sonra yeniden dene.', $name, 'finfo dosyayı okuyamadı');
        }

        if (in_array($type, self::EXECUTABLE_TYPES, true)) {
            throw new RejectedException(
                RejectedException::SIGNATURE_EXECUTABLE,
                'Dosyanın içi çalıştırılabilir bir program ya da betik. Güvenlik nedeniyle alınmıyor.',
                $name,
                "algılanan tür: $type",
            );
        }

        if (!in_array($type, $accepted, true)) {
            $suggest = self::extensionFor($type);
            $what = self::LABELS[$type] ?? 'başka bir türde';
            $message = $suggest !== null && $suggest !== $ext
                ? "Dosyanın adı .$ext ama içeriği $what. Doğru uzantıyla (.$suggest) yeniden kaydedip yükle."
                : "Dosyanın içeriği uzantısıyla (.$ext) uyuşmuyor; içeriği $what. Dosya bozuk ya da yeniden adlandırılmış olabilir.";
            throw new RejectedException(RejectedException::SIGNATURE_MISMATCH, $message, $name, "uzantı $ext, algılanan tür $type");
        }

        $text = in_array($ext, self::TEXT_EXTENSIONS, true);
        $found = self::findPhp($path, $text);
        if ($found !== null) {
            throw new RejectedException(
                RejectedException::SIGNATURE_EXECUTABLE,
                $text
                    ? 'Dosyada sunucuda çalışabilecek kod (PHP etiketi) var. Güvenlik nedeniyle alınmıyor.'
                    : 'Dosyanın içine sunucuda çalışabilecek kod gizlenmiş (çok kimlikli dosya). Güvenlik nedeniyle alınmıyor.',
                $name,
                ($text ? 'metin dosyasında' : "$type içinde") . " “{$found}”",
            );
        }

        return $type;
    }

    /** Bir MIME türü için TYPES'taki ilk uzantı (öneri için). */
    public static function extensionFor(string $type): ?string
    {
        foreach (self::TYPES as $ext => $types) {
            if ($types[0] === $type) {
                return $ext;
            }
        }

        return null;
    }

    /**
     * Dosyada PHP kodu izi var mı; varsa bulunan diziyi döner. Aranan: `<?php` ve `__halt_compiler`
     * (büyük/küçük harf duyarsız, PHP öyle okur); metin dosyalarında ayrıca `<?=`. Parça parça okunur;
     * parça sınırına düşen dizi kaçmasın diye önceki parçanın son baytları taşınır.
     */
    private static function findPhp(string $path, bool $shortTag): ?string
    {
        $needles = ['<?php', '__halt_compiler'];
        $h = fopen($path, 'rb');
        if ($h === false) {
            return 'okunamadı';   // okuyamadığını geçirme
        }
        try {
            $carry = strlen('__halt_compiler') - 1;
            $tail = '';
            while (!feof($h)) {
                $chunk = fread($h, 65536);
                if ($chunk === false) {
                    return 'okunamadı';
                }
                $buf = $tail . $chunk;
                foreach ($needles as $needle) {
                    if (stripos($buf, $needle) !== false) {
                        return $needle;
                    }
                }
                if ($shortTag && str_contains($buf, '<?=')) {
                    return '<?=';
                }
                $tail = substr($buf, -$carry);
            }

            return null;
        } finally {
            fclose($h);
        }
    }
}
