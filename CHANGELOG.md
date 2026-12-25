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
- Uzantı izin listesi `Aktar\Inspect\Extension`: `check($config, $istemciAdi)` adı temizler, son uzantıyı küçük harfle `allowed_extensions` listesinde arar ve izinli uzantıyı döner. Uzantısız ad, izinsiz uzantı ve aradaki parçalardan biri yasak uzantı olan ad (`kabuk.php.jpg`, `a.asp:.png`, `a.php .jpg`) reddedilir.
- Kullanıcıya gösterilecek reddetme hatası `Aktar\Exception\RejectedException`: Türkçe, yol içermeyen mesaj; program için sabit `reason` (`extension_missing`, `extension_not_allowed`, `extension_double`) ve temizlenmiş istemci adı.
- Boyut sınırı ve PHP yükleme hataları `Aktar\Inspect\Size`: `checkUploadError` (`UPLOAD_ERR_*` kodları Türkçe mesaja ve sabit `reason`'a çevrilir), `checkFile` (boş dosya ve geçerli sınır), `checkBatch` (dosya sayısı ve toplam boyut), `checkPostOverflow` (`post_max_size` aşılınca boş gelen `$_FILES`'ı `CONTENT_LENGTH`'ten tanır). Mesajdaki sınır, ayar ile php.ini sınırlarının en küçüğüdür.
- `RejectedException`'a yeni nedenler (`too_large`, `empty`, `partial`, `no_file`, `too_many`, `total_too_large`, `server_error`), yalnız günlük için `detail` alanı ve `isServerFault()`.
- İmza denetimi `Aktar\Inspect\Signature`: `check($yol, $uzanti, $istemciAdi, $ekTurler)` içeriğin MIME türünü `finfo` ile bulur, uzantının kabul ettiği türlerle (`Signature::TYPES`) karşılaştırır ve türü döner. Uyuşmazlıkta (`signature_mismatch`) mesaj doğru uzantıyı önerir. Çalıştırılabilir içerik (PHP, kabuk betiği, ELF, Windows programı) her uzantıda reddedilir (`signature_executable`); metin türleri ayrıca baştan sona PHP açılış etiketi için taranır. Tabloda olmayan izinli uzantı `ConfigurationException` verir.
- Saldırı derlemi `tests/SaldiriTest.php`: çift uzantılı adlar, ad hileleri (NUL, `%00`, `;`, `::$DATA`, bölünmez boşluk, sağdan sola işaret, tam genişlik nokta) ve çok kimlikli dosyalar ad ve içerik denetiminden art arda geçirilir; zararsız karşı örnekler de denenir.
- PHPUnit 11 testleri ve GitHub Actions: PHP 8.2, 8.3 ve 8.4 ile doğrulama, sözdizimi denetimi ve testler.

- Denetim hattı `Aktar\Pipeline\Pipeline`: `handleRequest($alan, $_FILES, $_SERVER, $_POST)` ve `process(list<Entry>)`. Aşamalar `yükleme → ad → boyut → karantina → imza`, ardından `withStage()` ile eklenenler (değişmez kopya döner). Karantinadan sonra gerçek boyut yeniden denetlenir. Reddedilen dosya karantinadan silinir; beklenmedik hata `server_error`, yapılandırma hatası yeniden atılır.
- `Aktar\Upload\UploadedFiles::from()`: tekli, çoklu (`dosya[]`) ve iç içe `$_FILES` alanlarını `Entry` listesine düzleştirir; boş yuvaları ve biçimi bozuk alanları atar.
- `Aktar\Pipeline\Result` ve `Report`: dosya başına sonuç, `accepted|partial|rejected` durumu, kullanıcının düzeltebileceği nedeni öne alan HTTP kodu, istemciye güvenli `toArray()` ve denetim karakterlerinden arındırılmış `logLines()`.
- Ret nedenleri kataloğu `Aktar\Reasons::ALL`: her neden için HTTP kodu, kısa başlık, kullanıcı düzeltebilir mi, istek düzeyinde mi. Katalogda olmayan neden (eklenen aşamalardan) için genel başlık.

- Kayıt arayüzü `Aktar\Log\Logger` ve olay nesnesi `Event` (`file.accepted`, `file.rejected`, `request.rejected`; `info`/`warning`/`error`). `Pipeline::withLogger()` her sonucu süresiyle, istek kimliğiyle ve kısaltılmış IP ile yazar; `process(..., context: [...])` ek alan kabul eder. Raporun `toArray()` çıktısında `request` kimliği.
- `JsonLinesLogger`: tek satırda bir JSON nesnesi, kilit dosyasıyla eş zamanlı yazma, boyuta göre döndürme (`keep` kadar eski dosya), `0640` izin. Yazılamazsa yüklemeyi bozmaz (`lastError()`); yanlış kurulumda `ConfigurationException`.
- `PsrBridge` (psr/log bağımlılığı olmadan PSR-3 kayıtçılarına iletme), `MemoryLogger`, `NullLogger`, `Anonymize::ip()` (IPv4 /24, IPv6 /48).
- Sürükle-bırak alanı: `Aktar\Ui\Dropzone::render()` ve `frontend/aktar.css`. JavaScript olmadan çalışır (alanı kaplayan gerçek dosya girdisi, `:valid` ile seçim görünümü, düz multipart form). `accept`, ipucu metni ve `data-*` sınırları `Config` ve php.ini'den gelir. Önceki gönderimin raporu verilirse dosya başına sonuçlar ve özet çizilir; her metin kaçırılır. Betik için satır şablonu, `<progress>` ilerleme çubuğu, durum sınıfları, açık/koyu tema, klavye odağı, azaltılmış hareket ve zorunlu renk kipi. Testi: `DropzoneTest`.
- Sürükle-bırak betiği `frontend/aktar.js`: çoklu dosya, seçimler arasında biriken liste, tarayıcıda ön denetim (uzantı, boyut, adet, toplam; `frontend/kurallar.js`), dosya başına ayrı istek (aynı anda 2) ve yüzdeli ilerleme çubuğu, gövde gidince belirsiz "Denetleniyor…" durumu, JSON rapordan satır sonucu ve özet, `aktar:dosya` / `aktar:bitti` olayları. Alan dışına bırakılan dosya sayfayı terk ettirmez. Kurallar Node testleriyle (`frontend/test/`) sınanır; CI'a Node işi eklendi.
- Sürükle-bırak bileşeninde iptal ve yeniden deneme: gönderimdeki dosya × ile iptal edilir (`XMLHttpRequest.abort`), **Yükle** sürerken **Durdur** olur. Geçici hatalar (bağlantı, 408/429/5xx) `Retry-After`'a uyarak en çok iki kez kendiliğinden yeniden gönderilir; olmazsa satırda **Yeniden dene** çıkar. İçerik reddi yeniden denenmez. `kurallar.js`: `yanitOku` artık `gecici` ve `tekrar` döndürür, yeni `bekleme()` ve `OTOMATIK_DENEME`. "Durdur" da `aktar:bitti` olayını yollar.
- Örnek uygulama `examples/basit/`: tek giriş noktalı yükleme sitesi (CSRF, JSON/HTML yanıt, JSON Lines kaydı, kimlikle hedefe taşıma, kilitli liste, `nosniff` + `CSP sandbox` ile dosya sunma). `tests/OrnekUygulamaTest.php` onu `php -S` ile başlatıp uçtan uca sınar.
- Görsel temizleme `Aktar\Pipeline\ImageStage` (aşama adı `görsel`, `ext-gd` gerekir): JPEG, PNG, GIF, WebP, BMP ve AVIF dosyaları `Aktar\Sanitize\ImageSanitizer` ile aynı biçimde yeniden kodlanır. Atılan meta veri (konum, EXIF, XMP, IPTC, renk profili, yorum, metin parçaları, zaman damgası, uygulama verisi, sona eklenmiş veri) dosyanın notuna Türkçe yazılır. Ayarlar: `jpeg_quality`, `webp_quality`, `avif_quality`, `png_level`, `animated` (`first_frame` | `reject`); bilinmeyen ya da aralık dışı ayar `ConfigurationException` verir. Sunucunun GD'si türü yazamıyorsa da `ConfigurationException`.
- `Aktar\Sanitize\MetaScan`: JPEG bölütlerini, PNG ve WebP parçalarını, GIF uzantılarını okuyarak meta veriyi, kare sayısını ve bozuk yapıyı bulur; görseli çözmez.
- Yeni ret nedenleri: `image_unreadable` (422, görsel açılamadı) ve `image_animated` (415, hareketli görsel).
- Görsel yön düzeltme: EXIF yön etiketi (JPEG APP1, PNG `eXIf`, WebP `EXIF`) yeniden kodlamadan önce piksellere uygulanır (8 yönün hepsi: döndürme ve aynalama). `MetaScan::orientation()`, sonuçta `orientation`, notta "yön düzeltildi: …". Ayar: `orient` (varsayılan açık).
- Piksel bombası sınırı: en × boy görsel çözülmeden başlıktan okunur. `max_pixels` (varsayılan 40 milyon), `max_side` (16 384) ya da `memory_limit`ten kalan bellek aşılırsa `image_too_large` (422) ile reddedilir; mesaj görselin boyutunu ve alınabilecek en büyük boyutu söyler.
- Örnek uygulama, GD kuruluysa görsel aşamasını kullanır.
- `Inspection::replaceContent()` ve `Quarantine::replace()`: aşama karantinadaki içeriği değiştirebilir; yeni dosya aynı denetimlerle yazılır, eskisi silinir, sonuçtaki kimlik/boyut/özet yenilenir. Reddedilen dosyanın güncel hâli karantinadan silinir.

### Güvenlik

- Çok kimlikli dosyalar: imza denetimi artık her dosyayı (yalnız metinleri değil) baştan sona `<?php` ve `__halt_compiler` için tarar. Gerçek bir GIF/JPEG/PNG/PDF başlığının ardına ya da içine gizlenmiş PHP `signature_executable` ile reddedilir. Metinlerde ayrıca `<?=` aranır. Bilinen sınır: ikili dosyalarda kısa etiket (`<?=`) aranmaz (rastlantısal eşleşme çok sık olur); onu görsellerin yeniden kodlanması kapatacak.
- Yeniden kodlanan görselde gizli kod, sona eklenmiş arşiv ve konum bilgisi kalmaz; çıktı yeniden taranır, bir şey kalırsa dosya saklanmaz.
- Yeniden kodlanmış görsel çıktısı da `<?php` ve `__halt_compiler` için taranır: piksel verisi, GD'nin sıkıştırılmış çıktısında kod oluşacak biçimde hazırlanabilir ("PNG IDAT içinde PHP"). Bulunursa dosya `signature_executable` ile reddedilir (`ImageSanitizer::codeMarker`).
- Çift uzantı denetimi IIS'in noktalı virgül (`kabuk.asp;.jpg`) ve yazıyla `%00` (`kabuk.php%00.jpg`) hilelerini de yakalar. `notlar.php-dersi.txt` gibi yalnız yasak sözcükle başlayan parçalar artık yanlışlıkla reddedilmez.

- PHP'nin `fopen(..., 'x')` çağrısı sarkan bir sembolik bağlantıyı izleyip gösterdiği yere dosya açabiliyor (O_EXCL'e rağmen). Karantina buna güvenmez: açmadan önce yolda hiçbir girdi olmadığına bakar, açtıktan sonra tanıtıcının inode'unu yoldaki normal dosyayla karşılaştırır. Testi: `QuarantineTest::testSembolikBaglantiyaYazmaz`.
