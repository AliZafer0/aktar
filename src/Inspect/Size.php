<?php

declare(strict_types=1);

namespace Aktar\Inspect;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Support\Bytes;
use Aktar\Support\ClientName;

/**
 * Boyut ve adet sınırları ile PHP'nin yükleme hata kodlarının (UPLOAD_ERR_*) kullanıcıya gösterilebilir
 * Türkçe hatalara çevrilmesi.
 *
 * Sınır her zaman Config::effectiveMaxFileSize()'dır: ayar ile php.ini'deki `upload_max_filesize` ve
 * `post_max_size` değerlerinin en küçüğü. Kullanıcıya yazılan sınır, gerçekten geçerli olan sınırdır.
 *
 * `post_max_size` aşılırsa PHP isteğin gövdesini hiç okumaz: `$_POST` ve `$_FILES` boş gelir, ortada
 * bir hata kodu bile yoktur. postOverflow() bu durumu CONTENT_LENGTH'ten tanır.
 */
final class Size
{
    private const PHP_ERRORS = [
        UPLOAD_ERR_NO_TMP_DIR => 'UPLOAD_ERR_NO_TMP_DIR: geçici dizin yok (upload_tmp_dir)',
        UPLOAD_ERR_CANT_WRITE => 'UPLOAD_ERR_CANT_WRITE: geçici dosya diske yazılamadı',
        UPLOAD_ERR_EXTENSION => 'UPLOAD_ERR_EXTENSION: bir PHP eklentisi yüklemeyi durdurdu',
    ];

    private function __construct()
    {
    }

    /**
     * PHP'nin `$_FILES[...]['error']` kodunu denetler; UPLOAD_ERR_OK değilse reddeder.
     *
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini sınamak için
     * @throws RejectedException
     */
    public static function checkUploadError(Config $config, int $error, string $clientName = '', ?array $ini = null): void
    {
        $name = $clientName === '' ? null : ClientName::clean($clientName);
        $limit = Bytes::format($config->effectiveMaxFileSize($ini));
        match ($error) {
            UPLOAD_ERR_OK => null,
            // INI_SIZE: upload_max_filesize aşıldı; FORM_SIZE: formdaki MAX_FILE_SIZE aşıldı. Kullanıcı için ikisi aynı.
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new RejectedException(
                RejectedException::TOO_LARGE,
                "Dosya çok büyük. En çok $limit olabilir.",
                $name,
                $error === UPLOAD_ERR_INI_SIZE ? 'UPLOAD_ERR_INI_SIZE' : 'UPLOAD_ERR_FORM_SIZE',
            ),
            UPLOAD_ERR_PARTIAL => throw new RejectedException(
                RejectedException::PARTIAL,
                'Dosya yarım geldi; bağlantı kesilmiş olabilir. Yeniden dene.',
                $name,
                'UPLOAD_ERR_PARTIAL',
            ),
            UPLOAD_ERR_NO_FILE => throw new RejectedException(RejectedException::NO_FILE, 'Dosya seçilmedi.', $name, 'UPLOAD_ERR_NO_FILE'),
            default => throw new RejectedException(
                RejectedException::SERVER_ERROR,
                'Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene.',
                $name,
                self::PHP_ERRORS[$error] ?? "bilinmeyen yükleme hata kodu: $error",
            ),
        };
    }

    /**
     * Tek dosyanın boyutu: boş olamaz, geçerli sınırı aşamaz.
     *
     * @param array{upload_max_filesize?: string|false, post_max_size?: string|false}|null $ini
     * @throws RejectedException
     */
    public static function checkFile(Config $config, int $size, string $clientName = '', ?array $ini = null): void
    {
        $name = $clientName === '' ? null : ClientName::clean($clientName);
        if ($size <= 0) {
            throw new RejectedException(RejectedException::EMPTY_FILE, 'Dosya boş.', $name);
        }
        $max = $config->effectiveMaxFileSize($ini);
        if ($size > $max) {
            throw new RejectedException(
                RejectedException::TOO_LARGE,
                sprintf('Dosya çok büyük (%s). En çok %s olabilir.', Bytes::format($size), Bytes::format($max)),
                $name,
            );
        }
    }

    /**
     * Bir istekteki dosyaların sayısı ve toplam boyutu.
     *
     * @param list<int> $sizes
     * @throws RejectedException
     */
    public static function checkBatch(Config $config, array $sizes): void
    {
        if (count($sizes) > $config->maxFiles) {
            throw new RejectedException(
                RejectedException::TOO_MANY,
                sprintf('Bir seferde en çok %d dosya gönderilebilir (%d seçildi).', $config->maxFiles, count($sizes)),
            );
        }
        $total = array_sum($sizes);
        if ($total > $config->maxTotalSize) {
            throw new RejectedException(
                RejectedException::TOTAL_TOO_LARGE,
                sprintf('Dosyaların toplamı çok büyük (%s). Bir seferde en çok %s gönderilebilir.', Bytes::format($total), Bytes::format($config->maxTotalSize)),
            );
        }
    }

    /**
     * `post_max_size` aşıldı mı? PHP bu durumda `$_POST` ve `$_FILES`'ı boş bırakır; ancak CONTENT_LENGTH söyler.
     *
     * @param array<string, mixed> $server $_SERVER
     * @param array<mixed> $files $_FILES
     * @param array<mixed> $post $_POST
     * @param array{post_max_size?: string|false}|null $ini
     * @throws RejectedException
     */
    public static function checkPostOverflow(array $server, array $files, array $post, ?array $ini = null): void
    {
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'POST' || $files !== [] || $post !== []) {
            return;
        }
        $length = $server['CONTENT_LENGTH'] ?? null;
        $limit = Bytes::fromIni($ini === null ? ini_get('post_max_size') : ($ini['post_max_size'] ?? false));
        if ($limit === null || !is_numeric($length) || (int) $length <= $limit) {
            return;
        }
        throw new RejectedException(
            RejectedException::TOTAL_TOO_LARGE,
            sprintf('Gönderilen dosyalar çok büyük (%s). Bir seferde en çok %s gönderilebilir.', Bytes::format((int) $length), Bytes::format($limit)),
            null,
            "post_max_size aşıldı: CONTENT_LENGTH $length > $limit",
        );
    }
}
