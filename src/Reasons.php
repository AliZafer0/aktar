<?php

declare(strict_types=1);

namespace Aktar;

use Aktar\Exception\RejectedException;

/**
 * Ret nedenleri kataloğu. RejectedException'daki her `reason` için:
 * - **http:** bir API'nin döneceği durum kodu,
 * - **title:** kısa Türkçe başlık (listeler, rozetler; ayrıntılı mesaj istisnanın kendisinde),
 * - **fix:** kullanıcı dosyayı ya da seçimini değiştirerek düzeltebilir mi; yanlışsa sorun sunucudadır,
 * - **batch:** neden tek dosyaya değil bütün isteğe mi ait.
 */
final class Reasons
{
    /** @var array<string, array{http: int, title: string, fix: bool, batch: bool}> */
    public const ALL = [
        RejectedException::NO_FILE => ['http' => 400, 'title' => 'Dosya seçilmedi', 'fix' => true, 'batch' => true],
        RejectedException::PARTIAL => ['http' => 400, 'title' => 'Dosya yarım geldi', 'fix' => true, 'batch' => false],
        RejectedException::EMPTY_FILE => ['http' => 422, 'title' => 'Dosya boş', 'fix' => true, 'batch' => false],
        RejectedException::TOO_LARGE => ['http' => 413, 'title' => 'Dosya çok büyük', 'fix' => true, 'batch' => false],
        RejectedException::TOO_MANY => ['http' => 413, 'title' => 'Çok fazla dosya', 'fix' => true, 'batch' => true],
        RejectedException::TOTAL_TOO_LARGE => ['http' => 413, 'title' => 'Dosyaların toplamı çok büyük', 'fix' => true, 'batch' => true],
        RejectedException::EXTENSION_MISSING => ['http' => 415, 'title' => 'Uzantı yok', 'fix' => true, 'batch' => false],
        RejectedException::EXTENSION_NOT_ALLOWED => ['http' => 415, 'title' => 'Bu tür alınmıyor', 'fix' => true, 'batch' => false],
        RejectedException::EXTENSION_DOUBLE => ['http' => 415, 'title' => 'Çift uzantı', 'fix' => true, 'batch' => false],
        RejectedException::SIGNATURE_MISMATCH => ['http' => 415, 'title' => 'İçerik uzantıyla uyuşmuyor', 'fix' => true, 'batch' => false],
        RejectedException::SIGNATURE_EXECUTABLE => ['http' => 422, 'title' => 'Çalıştırılabilir içerik', 'fix' => false, 'batch' => false],
        RejectedException::IMAGE_UNREADABLE => ['http' => 422, 'title' => 'Görsel açılamadı', 'fix' => true, 'batch' => false],
        RejectedException::IMAGE_TOO_LARGE => ['http' => 422, 'title' => 'Görsel çok büyük', 'fix' => true, 'batch' => false],
        RejectedException::IMAGE_ANIMATED => ['http' => 415, 'title' => 'Hareketli görsel', 'fix' => true, 'batch' => false],
        RejectedException::MALWARE => ['http' => 422, 'title' => 'Zararlı yazılım', 'fix' => false, 'batch' => false],
        RejectedException::SCAN_TOO_LARGE => ['http' => 413, 'title' => 'Taranamayacak kadar büyük', 'fix' => true, 'batch' => false],
        RejectedException::HTML_UNREADABLE => ['http' => 422, 'title' => 'HTML okunamadı', 'fix' => true, 'batch' => false],
        RejectedException::HTML_UNSAFE => ['http' => 422, 'title' => 'HTML\'de etkin içerik', 'fix' => true, 'batch' => false],
        RejectedException::SERVER_ERROR => ['http' => 500, 'title' => 'Sunucu hatası', 'fix' => false, 'batch' => false],
    ];

    private function __construct()
    {
    }

    /** @return array{http: int, title: string, fix: bool, batch: bool} */
    public static function describe(string $reason): array
    {
        return self::ALL[$reason] ?? ['http' => 422, 'title' => 'Dosya alınmadı', 'fix' => false, 'batch' => false];
    }

    public static function http(string $reason): int
    {
        return self::describe($reason)['http'];
    }

    public static function title(string $reason): string
    {
        return self::describe($reason)['title'];
    }
}
