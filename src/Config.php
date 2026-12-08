<?php

declare(strict_types=1);

namespace Aktar;

use Aktar\Exception\ConfigurationException;
use Aktar\Support\Bytes;
use Aktar\Support\Path;

/**
 * Aktar'ın bütün ayarları: dizinler ve sınırlar. Değişmez bir değer nesnesidir; kurulurken her alan
 * denetlenir, hatalı ayar sessizce düzeltilmez, `ConfigurationException` atılır. Böylece kurulum hatası
 * ilk yüklemede değil, uygulama açılırken ortaya çıkar.
 *
 * ```php
 * $config = Config::fromArray([
 *     'quarantine_dir' => '/var/lib/uygulama/karantina',
 *     'destination_dir' => '/var/lib/uygulama/dosyalar',
 *     'document_root' => $_SERVER['DOCUMENT_ROOT'],
 *     'max_file_size' => '10M',
 *     'allowed_extensions' => ['jpg', 'png', 'pdf'],
 * ]);
 * ```
 *
 * Güvenlik kuralları (değiştirilemez):
 * - Karantina web kökünün ve hedef dizinin dışında olmalı; hedef de karantinanın içinde olamaz.
 * - Sunucuda çalıştırılabilen uzantılara (php, phtml, phar, cgi, …) ve sunucu ayar dosyalarına
 *   (.htaccess, .user.ini) hiçbir ayarla izin verilemez.
 * - Dosya izinlerinde çalıştırma biti olamaz.
 */
final class Config
{
    public const DEFAULT_MAX_FILE_SIZE = 10 * 1048576;
    public const DEFAULT_MAX_FILES = 10;
    public const DEFAULT_FILE_MODE = 0640;
    public const DEFAULT_DIR_MODE = 0750;
    public const DEFAULT_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt'];

    /**
     * Hiçbir ayarla izin verilmeyen uzantılar: sunucuda betik olarak çalışabilenler, sunucu ayar dosyaları
     * ve Windows'ta doğrudan çalışan türler.
     */
    public const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'pgif', 'inc',
        'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'ashx', 'asmx', 'cer', 'jsp', 'jspx',
        'shtml', 'shtm', 'stm', 'htaccess', 'htpasswd', 'ini',
        'exe', 'com', 'bat', 'cmd', 'dll', 'msi', 'scr', 'vbs', 'vbe', 'wsf', 'hta', 'jar',
    ];

    /** fromArray'in tanıdığı anahtarlar; bilinmeyen anahtar (yazım hatası) reddedilir. */
    private const KEYS = [
        'quarantine_dir', 'destination_dir', 'document_root', 'max_file_size', 'max_total_size',
        'max_files', 'allowed_extensions', 'file_mode', 'dir_mode',
    ];

    public readonly string $quarantineDir;
    public readonly string $destinationDir;
    public readonly ?string $documentRoot;
    /** Tek dosyanın en büyük boyutu (bayt). */
    public readonly int $maxFileSize;
    /** Bir istekteki bütün dosyaların toplam en büyük boyutu (bayt). */
    public readonly int $maxTotalSize;
    /** Bir istekte en çok kaç dosya. */
    public readonly int $maxFiles;
    /** @var list<string> Küçük harf, noktasız, sıralı */
    public readonly array $allowedExtensions;
    public readonly int $fileMode;
    public readonly int $dirMode;

    /**
     * @param list<string>|null $allowedExtensions null: DEFAULT_EXTENSIONS
     * @throws ConfigurationException
     */
    public function __construct(
        string $quarantineDir,
        string $destinationDir,
        ?string $documentRoot = null,
        int|string $maxFileSize = self::DEFAULT_MAX_FILE_SIZE,
        int|string|null $maxTotalSize = null,
        int $maxFiles = self::DEFAULT_MAX_FILES,
        ?array $allowedExtensions = null,
        int $fileMode = self::DEFAULT_FILE_MODE,
        int $dirMode = self::DEFAULT_DIR_MODE,
    ) {
        $this->quarantineDir = Path::normalize($quarantineDir, 'quarantine_dir');
        $this->destinationDir = Path::normalize($destinationDir, 'destination_dir');
        $this->documentRoot = $documentRoot === null || $documentRoot === '' ? null : Path::normalize($documentRoot, 'document_root');
        $this->checkDirectories();

        $this->maxFileSize = Bytes::parse($maxFileSize, 'max_file_size');
        if ($this->maxFileSize < 1) {
            throw new ConfigurationException('max_file_size: en az 1 bayt olmalı');
        }
        if ($maxFiles < 1 || $maxFiles > 1000) {
            throw new ConfigurationException("max_files: 1 ile 1000 arasında olmalı ($maxFiles verildi)");
        }
        $this->maxFiles = $maxFiles;
        $this->maxTotalSize = $maxTotalSize === null
            ? self::saturatingMultiply($this->maxFileSize, $this->maxFiles)
            : Bytes::parse($maxTotalSize, 'max_total_size');
        if ($this->maxTotalSize < $this->maxFileSize) {
            throw new ConfigurationException(sprintf(
                'max_total_size (%s) max_file_size\'dan (%s) küçük olamaz',
                Bytes::format($this->maxTotalSize),
                Bytes::format($this->maxFileSize),
            ));
        }

        $this->allowedExtensions = self::extensions($allowedExtensions ?? self::DEFAULT_EXTENSIONS);
        $this->fileMode = self::mode($fileMode, 'file_mode', true);
        $this->dirMode = self::mode($dirMode, 'dir_mode', false);
    }

    /**
     * Dizi biçimindeki ayarlardan (yapılandırma dosyası, ortam) kurar. Bilinmeyen anahtar hata verir.
     *
     * @param array<string, mixed> $options
     * @throws ConfigurationException
     */
    public static function fromArray(array $options): self
    {
        $unknown = array_diff(array_keys($options), self::KEYS);
        if ($unknown !== []) {
            $key = (string) reset($unknown);
            $hint = self::closest($key);
            throw new ConfigurationException("bilinmeyen ayar: \"$key\"" . ($hint !== null ? " (\"$hint\" mı demek istedin?)" : ''));
        }
        foreach (['quarantine_dir', 'destination_dir'] as $required) {
            if (!isset($options[$required])) {
                throw new ConfigurationException("$required: zorunlu");
            }
        }

        $type = static function (string $key, string $expected, mixed $value): mixed {
            $ok = match ($expected) {
                'string' => is_string($value),
                'string|null' => $value === null || is_string($value),
                'size' => is_int($value) || is_string($value),
                'size|null' => $value === null || is_int($value) || is_string($value),
                'int' => is_int($value),
                'list|null' => $value === null || (is_array($value) && array_is_list($value)),
            };
            if (!$ok) {
                throw new ConfigurationException(sprintf('%s: %s bekleniyordu, %s verildi', $key, $expected, get_debug_type($value)));
            }
            return $value;
        };

        return new self(
            quarantineDir: $type('quarantine_dir', 'string', $options['quarantine_dir']),
            destinationDir: $type('destination_dir', 'string', $options['destination_dir']),
            documentRoot: $type('document_root', 'string|null', $options['document_root'] ?? null),
            maxFileSize: $type('max_file_size', 'size', $options['max_file_size'] ?? self::DEFAULT_MAX_FILE_SIZE),
            maxTotalSize: $type('max_total_size', 'size|null', $options['max_total_size'] ?? null),
            maxFiles: $type('max_files', 'int', $options['max_files'] ?? self::DEFAULT_MAX_FILES),
            allowedExtensions: $type('allowed_extensions', 'list|null', $options['allowed_extensions'] ?? null),
            fileMode: $type('file_mode', 'int', $options['file_mode'] ?? self::DEFAULT_FILE_MODE),
            dirMode: $type('dir_mode', 'int', $options['dir_mode'] ?? self::DEFAULT_DIR_MODE),
        );
    }

    /** @return array<string, mixed> fromArray ile geri kurulabilecek biçim */
    public function toArray(): array
    {
        return [
            'quarantine_dir' => $this->quarantineDir,
            'destination_dir' => $this->destinationDir,
            'document_root' => $this->documentRoot,
            'max_file_size' => $this->maxFileSize,
            'max_total_size' => $this->maxTotalSize,
            'max_files' => $this->maxFiles,
            'allowed_extensions' => $this->allowedExtensions,
            'file_mode' => $this->fileMode,
            'dir_mode' => $this->dirMode,
        ];
    }

    public function allowsExtension(string $extension): bool
    {
        return in_array(strtolower(ltrim($extension, '.')), $this->allowedExtensions, true);
    }

    /**
     * Gerçekte geçerli olan dosya sınırı: bu ayar ile PHP'nin `upload_max_filesize` ve `post_max_size`
     * değerlerinin en küçüğü. PHP sınırı daha küçükse büyük dosyalar Aktar'a hiç ulaşmaz.
     *
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini sınamak için; null: gerçek php.ini
     */
    public function effectiveMaxFileSize(?array $ini = null): int
    {
        $limits = [$this->maxFileSize];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $value = Bytes::fromIni($ini === null ? ini_get($key) : ($ini[$key] ?? false));
            if ($value !== null) {
                $limits[] = $value;
            }
        }
        return min($limits);
    }

    /**
     * Ayarlar ile ortam arasındaki uyumsuzluklar (hata değil, uyarı): PHP sınırları daha küçük,
     * dizin yok ya da yazılamıyor. Kurulum betiklerinde ve sağlık denetiminde göstermek için.
     *
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini
     * @return list<string>
     */
    public function warnings(?array $ini = null): array
    {
        $out = [];
        $effective = $this->effectiveMaxFileSize($ini);
        if ($effective < $this->maxFileSize) {
            $out[] = sprintf('PHP sınırı (%s) max_file_size\'dan (%s) küçük; büyük dosyalar PHP tarafından reddedilir', Bytes::format($effective), Bytes::format($this->maxFileSize));
        }
        foreach (['quarantine_dir' => $this->quarantineDir, 'destination_dir' => $this->destinationDir] as $key => $dir) {
            if (!is_dir($dir)) {
                $out[] = "$key yok: $dir";
            } elseif (!is_writable($dir)) {
                $out[] = "$key yazılabilir değil: $dir";
            }
        }
        return $out;
    }

    private function checkDirectories(): void
    {
        if ($this->quarantineDir === $this->destinationDir) {
            throw new ConfigurationException('quarantine_dir ile destination_dir aynı dizin olamaz');
        }
        if (Path::isWithin($this->quarantineDir, $this->destinationDir)) {
            throw new ConfigurationException('quarantine_dir, destination_dir\'in içinde olamaz: denetlenmemiş dosyalar hedefte görünür');
        }
        if (Path::isWithin($this->destinationDir, $this->quarantineDir)) {
            throw new ConfigurationException('destination_dir, quarantine_dir\'in içinde olamaz');
        }
        if ($this->documentRoot !== null && Path::isWithin($this->quarantineDir, $this->documentRoot)) {
            throw new ConfigurationException('quarantine_dir web kökünün (document_root) içinde olamaz: denetlenmemiş dosyalara tarayıcıdan ulaşılabilir');
        }
        if ($this->documentRoot !== null && Path::isWithin($this->documentRoot, $this->quarantineDir)) {
            throw new ConfigurationException('document_root, quarantine_dir\'in içinde olamaz');
        }
    }

    /**
     * @param array<mixed> $list
     * @return list<string>
     */
    private static function extensions(array $list): array
    {
        if ($list === []) {
            throw new ConfigurationException('allowed_extensions: en az bir uzantı gerekli');
        }
        $out = [];
        foreach ($list as $ext) {
            if (!is_string($ext)) {
                throw new ConfigurationException('allowed_extensions: her öğe metin olmalı');
            }
            $clean = strtolower(ltrim(trim($ext), '.'));
            if (!preg_match('/^[a-z0-9]{1,10}$/', $clean)) {
                throw new ConfigurationException("allowed_extensions: \"$ext\" geçersiz; yalnız harf ve rakam, en çok 10 karakter (çift uzantı yazılmaz)");
            }
            if (in_array($clean, self::FORBIDDEN_EXTENSIONS, true)) {
                throw new ConfigurationException("allowed_extensions: \"$clean\" sunucuda çalıştırılabilir ya da sunucu ayarı olabilir; buna izin verilemez");
            }
            $out[$clean] = true;
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    private static function mode(int $mode, string $field, bool $file): int
    {
        if ($mode < 0 || $mode > 0777) {
            throw new ConfigurationException(sprintf('%s: 0000–0777 arasında olmalı (%04o verildi)', $field, $mode));
        }
        if ($mode & 0002) {
            throw new ConfigurationException(sprintf('%s: herkese yazma izni verilemez (%04o)', $field, $mode));
        }
        if ($file && ($mode & 0111)) {
            throw new ConfigurationException(sprintf('%s: dosyalara çalıştırma izni verilemez (%04o); örneğin 0640 kullan', $field, $mode));
        }
        if ($file && !($mode & 0400)) {
            throw new ConfigurationException(sprintf('%s: sahibi dosyayı okuyabilmeli (%04o)', $field, $mode));
        }
        if (!$file && ($mode & 0700) !== 0700) {
            throw new ConfigurationException(sprintf('%s: sahibinin okuma, yazma ve geçiş izni olmalı (%04o); örneğin 0750 kullan', $field, $mode));
        }
        return $mode;
    }

    private static function saturatingMultiply(int $a, int $b): int
    {
        return $a > intdiv(PHP_INT_MAX, $b) ? PHP_INT_MAX : $a * $b;
    }

    private static function closest(string $key): ?string
    {
        $best = null;
        $bestDistance = 4;
        foreach (self::KEYS as $known) {
            $d = levenshtein(strtolower($key), $known);
            if ($d < $bestDistance) {
                [$best, $bestDistance] = [$known, $d];
            }
        }
        return $best;
    }
}
