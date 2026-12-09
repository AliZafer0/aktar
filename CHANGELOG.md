# Değişiklik günlüğü

Bu dosya [Keep a Changelog](https://keepachangelog.com/tr-TR/1.1.0/) düzenini, sürüm numaraları [Anlamsal Sürümleme](https://semver.org/lang/tr/)'yi izler. İlk sürüm 0.1.0 olacak.

## [Yayımlanmadı]

### Eklendi

- Composer paketi `alizafer0/aktar` (PHP 8.2+, `ext-fileinfo`), PSR-4 `Aktar\` ad alanı.
- Ortak istisna arayüzü `Aktar\Exception\AktarException` ve ayar hataları için `ConfigurationException`.
- Yapılandırma nesnesi `Aktar\Config`: karantina ve hedef dizinleri, web kökü, dosya ve toplam boyut sınırı, dosya sayısı, izinli uzantılar, dosya ve dizin izinleri. Değişmezdir ve kurulurken denetlenir. `fromArray()` bilinmeyen anahtarı en yakın doğru adı önererek reddeder.
- Değiştirilemez güvenlik kuralları: karantina web kökünün ve hedefin dışında olmalı (yollar `realpath` ile çözülür, `..` ve bağlantı hileleri işe yaramaz); çalıştırılabilir ve sunucu ayarı uzantılarına izin verilmez; dosya izninde çalıştırma biti olamaz.
- `effectiveMaxFileSize()` ve `warnings()`: ayarları php.ini sınırları ve dizinlerin durumuyla karşılaştırır.
- `Aktar\Support\Bytes` (`10M`, `1.5G` okuma, php.ini kurallarıyla okuma, Türkçe biçimleme) ve `Aktar\Support\Path`.
- Karantina `Aktar\Upload\Quarantine`: `storeUpload` (yalnız `is_uploaded_file`), `storeLocal`, `storeStream`, `path`, `exists`, `remove`. Dosyalar web kökü dışına, 128 bitlik rastgele ve uzantısız adla, alt dizinlere dağıtılarak, `file_mode` izniyle (çalıştırma biti olmadan) yazılır. Kopyalarken boyut sınırı sayılır, SHA-256 hesaplanır, hata olursa yarım dosya silinir. Sonuç `QuarantinedFile` değer nesnesidir.
- Her yazmadan önce karantina dizini yeniden denetlenir: sembolik bağlantıyla değiştirilmiş, web kökünün içine düşmüş ya da herkese yazılabilir dizine yazılmaz.
- `Aktar\Support\ClientName`: istemci adından yol parçalarını, denetim ve yön değiştirme karakterlerini, geçersiz UTF-8'i atar.
- `QuarantineException` (hata türleri sabitlerle: güvensiz dizin, yüklenmemiş dosya, sınır, okuma, yazma, geçersiz kimlik).

### Güvenlik

- PHP'nin `fopen(..., 'x')` çağrısı sarkan bir sembolik bağlantıyı izleyip gösterdiği yere dosya açabiliyor (O_EXCL'e rağmen). Karantina buna güvenmez: açmadan önce yolda hiçbir girdi olmadığına bakar, açtıktan sonra tanıtıcının inode'unu yoldaki normal dosyayla karşılaştırır. Testi: `QuarantineTest::testSembolikBaglantiyaYazmaz`.

### Eklendi (altyapı)

- PHPUnit 11 testleri ve GitHub Actions: PHP 8.2, 8.3 ve 8.4 ile doğrulama, sözdizimi denetimi ve testler.
