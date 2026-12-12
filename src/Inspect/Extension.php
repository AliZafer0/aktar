<?php

declare(strict_types=1);

namespace Aktar\Inspect;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Support\ClientName;

/**
 * Uzantı izin listesi. Yalnız istemcinin verdiği ada bakar; içeriğin gerçekten o türde olup olmadığını
 * imza denetimi söyler (sonraki adım). Diskteki ad zaten rastgele ve uzantısız olduğundan bu denetim
 * dosyanın sunucuda çalışmasını değil, istenmeyen türlerin içeri girmesini önler.
 *
 * Kurallar:
 * - Ad önce ClientName ile temizlenir: yol parçaları, denetim ve yön değiştirme karakterleri, sondaki
 *   nokta ve boşluklar atılır ("fatura\u{202E}gpj.exe" → "faturagpj.exe", "a.php." → "a.php").
 * - Uzantı son noktadan sonrasıdır, küçük harfe çevrilir ("FOTO.JPG" → "jpg"). Uzantısız ad reddedilir.
 * - Uzantı Config::allowedExtensions içinde olmalı; takma ad yoktur ("jpeg" ayrıca yazılmalı).
 * - Aradaki parçalardan biri yasak bir uzantıysa ("kabuk.php.jpg", "a.phtml.png", "a.php;.jpg") ad
 *   reddedilir. Dosya bir gün özgün adıyla yanlış ayarlı bir sunucuya konursa çift uzantı yeniden tehlikeli
 *   olur. "notlar.php-dersi.txt" gibi yalnız yasak sözcükle başlayan parçalar geçer.
 */
final class Extension
{
    private function __construct()
    {
    }

    /** Temizlenmiş adın uzantısı (küçük harf, noktasız); yoksa null. */
    public static function of(string $clientName): ?string
    {
        $name = ClientName::clean($clientName);
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0 || $dot === strlen($name) - 1) {
            return null;
        }
        return strtolower(substr($name, $dot + 1));
    }

    /**
     * Adı denetler, izinli uzantıyı döner.
     *
     * @throws RejectedException
     */
    public static function check(Config $config, string $clientName): string
    {
        $name = ClientName::clean($clientName);
        $allowed = implode(', ', $config->allowedExtensions);
        $ext = self::of($name);
        if ($ext === null) {
            throw new RejectedException(
                RejectedException::EXTENSION_MISSING,
                "Dosyanın uzantısı yok. Alınan türler: $allowed.",
                $name,
            );
        }
        if (!preg_match('/^[a-z0-9]{1,10}$/', $ext) || !$config->allowsExtension($ext)) {
            $shown = preg_match('/^[a-z0-9]{1,10}$/', $ext) ? "“.{$ext}” uzantılı dosyalar" : 'Bu türde dosyalar';
            throw new RejectedException(
                RejectedException::EXTENSION_NOT_ALLOWED,
                "$shown alınmıyor. Alınan türler: $allowed.",
                $name,
            );
        }
        $parts = explode('.', $name);
        foreach (array_slice($parts, 1, -1) as $part) {
            // "php ", "php:", "php;", "php%00" gibi kuyruklu parçalar da sayılır: Windows sondaki boşluğu ve ADS'yi
            // yok sayar, IIS noktalı virgülden sonrasını okumaz, kötü kodlanmış bir yol %00'da kesilir.
            // "php-dersi" ise bir uzantı değildir; tire ya da harfle süren parça geçer.
            if (preg_match('/^([a-z0-9]+)(?:$|[\s\x{00A0}:;%])/iu', trim($part), $m) && in_array(strtolower($m[1]), Config::FORBIDDEN_EXTENSIONS, true)) {
                throw new RejectedException(
                    RejectedException::EXTENSION_DOUBLE,
                    "Dosya adında çalıştırılabilir bir uzantı var (“.{$m[1]}”). Güvenlik nedeniyle alınmıyor; dosyayı yeniden adlandır.",
                    $name,
                );
            }
        }
        return $ext;
    }
}
