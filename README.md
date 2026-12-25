<div align="center">

<img src="docs/kapak.jpg" alt="Aktar: yükleme, karantina, denetim ve içe aktarma adımlarını gösteren akış" width="100%">

# Aktar

**Güvenli dosya yükleme ve içe aktarma kiti.**<br>
Her dosya içeri girmeden önce karantinada denetlenir ve temizlenir.

[![Durum](https://img.shields.io/badge/durum-geli%C5%9Ftiriliyor-d6a756?style=flat-square)](#yapı)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-9b2a22?style=flat-square)](#yapı)
[![Lisans: MIT](https://img.shields.io/badge/lisans-MIT-263b5e?style=flat-square)](LICENSE)

</div>

---

Hemen her web uygulaması bir noktada kullanıcıdan dosya alır ve her seferinde aynı akış yeniden yazılır: yükle, doğrula, tara, temizle, içeri al. Aktar bu akışı tek, bağımsız ve güvenli bir pakette topluyor.

> **Durum:** Aktar geliştirme aşamasında. Depoda bugün kitaplığın iskeleti (Composer paketi, PHPUnit, sürekli tümleştirme), yapılandırma nesnesi ve tasarım var; hat adım adım ekleniyor. Değişiklikler [CHANGELOG](CHANGELOG.md)'da.

🐙 [@AliZafer0](https://github.com/AliZafer0) · 🧶 [Tezgâh](https://github.com/AliZafer0/tezgah)

## Sahne

Hedeflenen özellikler:

- **Sürükle-bırak arayüz:** çoklu dosya, ilerleme çubuğu, iptal; bağımlılıksız JavaScript.
- **Karantina:** her dosya önce web kökü dışına, rastgele adla ve çalıştırma izni olmadan yazılır.
- **Denetim:** uzantı izin listesi, boyut sınırı, dosyanın ilk baytlarındaki imzayla gerçek tür, isteğe bağlı antivirüs.
- **Temizleme:** görsellerden meta veri (EXIF, konum) atılır; HTML izin listesiyle süzülür; PDF ve Office belgelerinde etkin içerik denetlenir.
- **İçe aktarma:** temiz dosya hedefe taşınır, kaydı tutulur; reddedilen dosya nedeniyle birlikte karantinada kalır.

## Atölye

```text
sürükle-bırak arayüz → yükleme → karantina → denetim → temizleme → içe aktarma
                                     │
                                     └─ reddedilen dosya karantinada kalır, nedeni kaydedilir
```

- **İmza denetimi:** Dosya türü uzantıya değil içeriğe göre belirlenir (`finfo`). Uzantısıyla çelişen dosya reddedilir; örneğin `.jpg` adlı bir PHP betiği içeri giremez.
- **Antivirüs:** ClamAV, `clamd` soketi üzerinden çağrılır. Kurulu değilse ya dosya alınmaz ya da (isteğe bağlı) tarama atlanır ve kayda yazılır.
- **Görseller:** `ImageStage` aşaması JPEG, PNG, GIF, WebP, BMP ve AVIF dosyalarını GD ile çözüp aynı biçimde yeniden kodlar ve karantinadaki içeriğin yerine yazar (`ext-gd` gerekir). Çıktıda yalnız pikseller kalır: EXIF (konum dahil), XMP, IPTC, renk profili, yorumlar, PNG metin ve zaman parçaları ve dosyanın sonuna eklenmiş her şey atılır. Saydamlık ve boyutlar korunur.

  ```php
  use Aktar\Pipeline\ImageStage;

  $hat = (new Pipeline($config))->withStage(new ImageStage([
      'jpeg_quality' => 90,          // 1–100 (WebP: webp_quality 90, AVIF: avif_quality 70)
      'png_level'    => 6,           // 0–9, kayıpsız
      'animated'     => 'first_frame', // hareketli GIF/PNG: ilk kare ya da 'reject'
      'max_pixels'   => 40_000_000,  // piksel bombası sınırı (en × boy)
      'max_side'     => 16_384,      // bir kenarın en çok uzunluğu
      'orient'       => true,        // EXIF yönünü piksellere uygula
  ]));
  ```

  Ne atıldığı dosyanın notuna yazılır (`notes['görsel']`: "Görsel yeniden kodlandı; atılanlar: konum (GPS), EXIF …"); dosyanın kimliği, boyutu ve SHA-256 özeti yeni içeriğe göre yenilenir. Çıktı yeniden taranır, meta veri kalırsa dosya alınmaz. Çözülemeyen görsel `image_unreadable` (422), kabul edilmeyen hareketli görsel `image_animated` (415) ile reddedilir; GD hareketli WebP okuyamadığından o her zaman reddedilir. Meta veriyi yalnız görmek için `Aktar\Sanitize\MetaScan::scan($baytlar, $tur)` kullanılabilir. Tarama görseli çözmez, dosya boyuyla doğrusal sürer ve yalan uzunluk alanlarında `broken` döner; AVIF'te EXIF'in yeri çözülmediği için konum ayrıca işaretlenmez (EXIF'le birlikte atılır).

  **Bozuk girdi:** Kesik, rastgele bozulmuş ya da uzunluk alanları yalan söyleyen görseller ya temiz bir çıktıya dönüşür ya da `image_unreadable` ile reddedilir; testler her biçimde yaklaşık 250 böyle girdi dener. Sistemdeki libpng, CRC ve parça hatalarını PHP'ye değil doğrudan stderr'e yazar (`libpng warning: …`). Bu satırlar php-fpm günlüğünde görülebilir, zararsızdır.

  **Yön:** Telefonlar fotoğrafı çoğu zaman yan kaydedip "90° döndürerek göster" diye bir EXIF etiketi (Orientation) ekler. EXIF atılınca bu bilgi de gider; bu yüzden yön (JPEG, PNG `eXIf`, WebP) önce piksellere uygulanır. Dik çekilmiş fotoğraf dik kalır, notta "yön düzeltildi: saat yönünde 90° döndürüldü" yazar. `'orient' => false` bunu kapatır. AVIF'in kendi döndürme kutuları (`irot`, `imir`) okunmaz.

  **Piksel bombası:** Birkaç KB'lık bir PNG, başlığında 50 000 × 50 000 piksel olduğunu söyleyebilir. GD onu açmaya kalkarsa piksel başına 4 bayttan 10 GB bellek ister. En ve boy, görsel çözülmeden önce başlıktan okunur (`getimagesizefromstring`). `max_pixels` ya da `max_side` aşılırsa dosya `image_too_large` (422) ile reddedilir. Ayrıca gereken bellek (döndürme gerekiyorsa iki katı) `memory_limit`ten kalanla karşılaştırılır; sığmayan görsel de aynı nedenle, sunucunun alabileceği en büyük boyut söylenerek reddedilir. 12 MP'lik bir telefon fotoğrafı için `memory_limit` en az 128M, 48 MP için 512M olmalı.
- **HTML temizleme:** `HtmlStage` aşaması `.html`/`.htm` uzantılı ya da içeriği `text/html` olan dosyayı `Aktar\Sanitize\HtmlSanitizer` ile izin listesinden geçirir ve karantinadaki içeriğin yerine temiz bir belge yazar. Belge libxml ile ağaca ayrıştırılır, ama ağaç olduğu gibi kaydedilmez. Çıktıyı temizleyici kendisi yazar: yalnız izin verilen öğeler ve öznitelikler yazılır, bütün metin ve değerler kaçışlanır.

  ```php
  use Aktar\Pipeline\HtmlStage;

  $hat = (new Pipeline($config))->withStage(new HtmlStage());                        // temizle, kabul et
  $hat = (new Pipeline($config))->withStage(new HtmlStage(rejectDangerous: true));   // saldırı belirtisi varsa alma
  $hat = (new Pipeline($config))->withStage(new HtmlStage(['images' => 'none', 'relative_urls' => true]));
  ```

  - **Öğeler:** Metin, başlık, liste, tablo, alıntı, kod, bağlantı, görsel, `details`/`summary` ve anlamsal bölümler (`HtmlSanitizer::ELEMENTS`). Tanınmayan öğe (`font`, `center`, `label`…) açılır, içeriği kalır. Bazı öğeler içerikleriyle birlikte atılır (`HtmlSanitizer::DROP`):
    - betik ve ham metin bağlamı açanlar: `script`, `style`, `textarea`, `title`, `xmp`, `noscript`, `template`, `plaintext`;
    - ad alanı değiştirenler: `svg`, `math`;
    - gömülü içerik: `iframe`, `object`, `embed`, `audio`, `video`;
    - formlar;
    - `base`, `meta`, `link`.

    Yorumlar ve işleme yönergeleri yazılmaz.
  - **Öznitelikler:** Her öğede yalnız `title`, `lang`, `dir`; ötekiler öğe başına. Değerler biçime göre denetlenir: sayılar sayı, `dir` yalnız `ltr`/`rtl`/`auto`, `target` yalnız `_blank` olabilir. Hiçbir zaman yazılmayanlar:
    - `on…` olay öznitelikleri ve `style`;
    - `id`, `name`, `class`: sayfadaki nesneleri ezmesin (DOM clobbering), CSS ile veri sızdırılmasın.
  - **Adresler:** `href`, `src`, `cite` için şemalar `http`, `https`, `mailto`, `tel` ve sayfa içi `#…`. Tarayıcılar adresteki sekme ve satır sonlarını yok sayar (`java⇥script:` çalışır); şema bu karakterler atılarak okunur, varlıklar (`&#106;`) çözülmüş hâliyle denetlenir. `//alan` `https://alan`'a çevrilir.
    - Göreli adresler (`/yol`, `sayfa.html`) belgeyi sunan siteye gider, öntanımlı olarak atılır (`relative_urls`).
    - Dış bağlantılara `rel="noopener noreferrer nofollow ugc"` eklenir.
    - Görseller öntanımlı olarak yalnız gömülü raster (`data:image/png|jpeg|gif|webp;base64`) olabilir; dış görsel, belgeyi açanın IP adresini sızdırır ve izleme pikseli olabilir. `images: 'all'` dış görsellere izin verir, `'none'` görselleri kapatır. Kaynağı atılan görselin yerine alt metni kalır.
  - **Belge:** Çıktı `<meta charset="utf-8">`, `no-referrer` ve bir güvenlik politikası meta etiketiyle başlayan tam bir HTML5 belgesidir. Politika betik, form, çerçeve ve dış kaynağı kapatır (`csp_meta`). Belgenin başlığı (`title`) korunur.
    - Kodlama: Geçerli UTF-8 olduğu gibi okunur, belgedeki yanlış `<meta charset>` yok sayılır. UTF-8 olmayan belge bildirdiği kodlamadan çevrilir (`windows-1254`, `iso-8859-9`…). Bozuk baytlar `U+FFFD` olur.
    - Denetim karakterleri ve yön değiştiren Unicode karakterleri atılır.
  - **Sınırlar:** 5 MB, 200 000 düğüm, 256 iç içe düzey. Aşan belge `html_unreadable` (422) ile reddedilir.
  - **Not ve ret:** Neyin atıldığı dosyanın notuna yazılır: "HTML temizlendi; atılanlar: 2 script öğesi, 1 olay özniteliği (on…), 1 javascript: adresi". `rejectDangerous` açıksa betik, olay özniteliği ya da tehlikeli adres taşıyan belge `html_unsafe` (422) ile hiç alınmaz.
  - **Testler:** `tests/HtmlSanitizeTest.php` 52 saldırı vektörüyle çalışır: XSS, şema gizleme, mXSS (`noscript`, `math`/`style`, `svg`), `textarea`/`title` kaçışı, yorumlar, CDATA, ad alanlı öznitelikler, DOM ezme, yön değiştiriciler. Her çıktı yeniden ayrıştırılır; öğe, öznitelik ve adres izin listesinde olmalı. Temiz çıktı ikinci kez temizlenince değişmemeli; böylece ayrıştırıcılar arasında okuma farkı kalmaz.
  - **Tarayıcı denemesi:** Aynı derlem ve 10 ek vektör Chromium'da güvenlik politikası etiketi olmadan açıldı. Temizlenmemiş hâllerin 31'i çalıştı, temizlenmişlerin hiçbiri çalışmadı.
  - **Sınır:** HTML'i kullanıcıya göstereceksen yine `Content-Security-Policy: sandbox` ile ya da indirme (`attachment`) olarak sun. Örnek uygulama bunu yapar. Temizleyici HTML'i zararsızlaştırır, sunucunun yanıt başlıklarının yerini tutmaz.

- **Virüs taraması:** `VirusStage` karantinadaki dosyayı ClamAV'ın artalan sürecine (clamd) soket üzerinden akış olarak taratır (`INSTREAM`). Dosyanın clamd'nin okuyabileceği bir yere konması gerekmez; clamd başka bir makinede de çalışabilir.

  ```php
  use Aktar\Pipeline\VirusStage;
  use Aktar\Scan\ClamdClient;

  $hat = (new Pipeline($config))
      ->withStage(new VirusStage(new ClamdClient('unix:///var/run/clamav/clamd.ctl', timeout: 30)))
      ->withStage(new ImageStage());
  ```

  Zararlı yazılım bulunan dosya `malware` (422) ile reddedilir; mesajda imzanın adı geçer (clamd'den geldiği için yazdırılabilir kısa bir metne indirgenir).

  **ClamAV yoksa:** `VirusStage::detect()` yaygın soket yollarını sırayla dener ve PING'e yanıt veren ilkini kullanır. Tarayıcıya ulaşılamazsa ne olacağını ikinci değiştirgen belirler:

  ```php
  // Öntanımlı: tarayıcı yoksa dosya alınmaz (server_error).
  $virus = VirusStage::detect();
  // Tarayıcı yoksa dosyayı taramadan al, günlüğe yaz.
  $virus = VirusStage::detect(VirusStage::SKIP, logger: $logger);
  ```

  `SKIP` kipinde taranmayan her dosya günlüğe kimliğiyle `scan.skipped` uyarısı olarak yazılır, sonradan bulunup taratılabilir. Kullanıcıya söylenmez: söylenirse tarayıcının kapalı olduğu dışarıdan anlaşılır. `skipped()` atlanan dosya sayısını verir. Bir kez ulaşılamayınca 30 saniye (`retryAfter`) yeniden bağlanmaya çalışılmaz, çok dosyalı istekte her dosya bağlantı zaman aşımını beklemez.

  Atlama **yalnız bağlanılamadığında** olur. Zaman aşımı, clamd hatası ve bozuk yanıt her kipte `server_error`'dır: tarayıcıyı yoracak bir dosya hazırlayıp taramayı atlatmak mümkün olmasın. Aynı nedenle tarama sınırından (`maxBytes`, öntanımlı 25 MB, clamd'nin `StreamMaxLength` öntanımlısı) büyük dosya taranmadan alınmaz, `scan_too_large` (413) ile reddedilir; clamd'nin kendi sınırı daha küçükse onun yanıtı da aynı nedene çevrilir. Sunucudaki `StreamMaxLength` farklıysa `maxBytes`'ı ona eşitle.

  Gerçek clamd ile EICAR testi: `AKTAR_CLAMD=unix:///var/run/clamav/clamd.ctl vendor/bin/phpunit tests/GercekClamdTest.php`. EICAR zararsız bir test dizesidir; bütün tarayıcılar onu bulur. Test clamd'ye yalnız akış gönderir, ayarına dokunmaz. Zip içindeki EICAR da bulunur. Dizenin dosyanın başında olması gerekir; ortadaki EICAR'ı clamd tanım gereği saymaz. Sahte clamd testleri (`tests/araclar/sahte-clamd.php`) her zaman çalışır.

  Tarama yapılamazsa (REJECT kipinde) dosya alınmaz. `ClamdException::kind` nedenini söyler: `unavailable` (bağlanılamadı), `timeout`, `size_limit` (clamd'nin `StreamMaxLength` sınırı aşıldı), `error`, `protocol`. Hat bunu kullanıcıya `server_error` olarak, ayrıntıyı günlüğe yazar. `ClamdClient::ping()` ve `version()` kurulumu denetlemek için. Yaygın soket yolları `ClamdClient::COMMON_ADDRESSES`'ta. Virüs aşaması görsel temizlemeden önce eklenmeli: yeniden kodlanan görselde bulunacak bir şey kalmaz, kullanıcıya da asıl dosyanın neden alınmadığı söylenebilir.
- **Yapılandırma:** Bütün ayarlar değişmez bir `Aktar\Config` nesnesinde toplanır. Nesne kurulurken her alan denetlenir; hatalı bir ayar sessizce düzeltilmez, `ConfigurationException` atılır. Böylece kurulum hatası ilk yüklemede değil, uygulama açılırken görünür.

  ```php
  use Aktar\Config;

  $config = Config::fromArray([
      'quarantine_dir'     => '/var/lib/uygulama/karantina',  // zorunlu, mutlak yol
      'destination_dir'    => '/var/lib/uygulama/dosyalar',   // zorunlu, mutlak yol
      'document_root'      => $_SERVER['DOCUMENT_ROOT'],      // verilirse karantina bunun dışında olmalı
      'max_file_size'      => '10M',                          // tek dosya (varsayılan 10M)
      'max_total_size'     => '50M',                          // bir istekteki toplam (varsayılan: dosya × adet)
      'max_files'          => 5,                              // bir istekteki dosya sayısı (varsayılan 10)
      'allowed_extensions' => ['jpg', 'png', 'pdf'],
      'file_mode'          => 0640,                           // çalıştırma biti olamaz
      'dir_mode'           => 0750,
  ]);

  $config->effectiveMaxFileSize();  // ayar ile php.ini sınırlarının (upload_max_filesize, post_max_size) en küçüğü
  $config->warnings();              // PHP sınırı küçük, dizin yok ya da yazılamıyor gibi uyarılar
  ```

  Hiçbir ayarla gevşetilemeyen kurallar:
  - Karantina web kökünün ve hedef dizinin dışında olmalıdır. Yollar `realpath` ile çözüldüğü için `..` ya da sembolik bağlantıyla bu kural atlatılamaz.
  - Sunucuda çalışabilen uzantılara (`php`, `phtml`, `phar`, `cgi`, `asp`, `jsp`, …), sunucu ayar dosyalarına (`htaccess`, `ini`) ve Windows çalıştırılabilirlerine izin verilemez. Çift uzantı (`php.jpg`) da yazılamaz.
  - Dosya izinlerinde çalıştırma biti, dosya ve dizinlerde herkese yazma izni olamaz.
  - Bilinmeyen bir ayar anahtarı (yazım hatası) reddedilir. Hata mesajı en yakın doğru adı önerir.
- **Karantina:** `Aktar\Upload\Quarantine` dosyayı denetimden önce karantinaya yazar.

  ```php
  $karantina = new Quarantine($config);
  $dosya = $karantina->storeUpload($_FILES['belge']['tmp_name'], $_FILES['belge']['name']);
  $dosya->id;          // "3f9c…" 32 karakter; diskteki ad, uzantısız
  $dosya->sha256;      // içerik özeti
  $dosya->clientName;  // temizlenmiş istemci adı, yalnız gösterim için
  ```

  - Diskteki ad 128 bitlik rastgele bir kimliktir, uzantısı yoktur. İstemcinin verdiği ad yola hiç girmez; `../`, çift uzantı ya da `.htaccess` gibi adlar bir şey değiştiremez. Dosyalar kimliğin ilk iki karakteriyle alt dizinlere dağılır.
  - Dosya `file_mode` ile (varsayılan `0640`) oluşturulur. İzin içerik yazılmadan önce verilir, yazdıktan sonra yeniden denetlenir. umask `0` olsa bile çalıştırma biti kalmaz.
  - Her yazmadan önce dizin yeniden çözülür. Karantina sonradan bir sembolik bağlantıyla değiştirilmişse, web kökünün içine düşmüşse ya da herkese yazılabiliyorsa yazılmaz.
  - Yolda bir dosya ya da bağlantı varsa üzerine yazılmaz. PHP'nin `x` (O_EXCL) kipi sarkan bir sembolik bağlantıyı izleyip gösterdiği yere dosya açabiliyor. Bu yüzden açmadan önce yol, açtıktan sonra da açılan dosyanın inode'u denetlenir.
  - Kopyalarken `max_file_size` sayılır. Sınır aşılırsa, okuma ya da yazma bozulursa yarım dosya silinir. `storeUpload` yalnız bu istekte gerçekten yüklenmiş dosyayı (`is_uploaded_file`) kabul eder. `storeLocal` ve `storeStream` komut satırından içe aktarma ve parça parça yükleme içindir.
  - İstemci adı ayrıca temizlenir (`Support\ClientName`): yol parçaları, denetim karakterleri, yön değiştiren Unicode karakterleri (`fatura‮gpj.exe` hilesi) ve geçersiz UTF-8 atılır, 255 baytla sınırlanır.
- **Uzantı izin listesi:** `Aktar\Inspect\Extension` istemcinin verdiği adı denetler.

  ```php
  try {
      $uzanti = Extension::check($config, $_FILES['belge']['name']);   // "jpg"
  } catch (RejectedException $e) {
      $e->reason;        // "extension_not_allowed" gibi sabit bir neden
      $e->getMessage();  // "“.exe” uzantılı dosyalar alınmıyor. Alınan türler: jpg, pdf, png."
  }
  ```

  - Ad önce temizlenir; sondaki nokta ve boşluklar (`kabuk.php.`), yön değiştiren karakterler (`fatura‮gpj.exe`) ve yol parçaları uzantıyı gizleyemez.
  - Uzantı son noktadan sonrasıdır ve küçük harfe çevrilir. Takma ad yoktur: `jpeg` almak istiyorsan listeye ayrıca yaz.
  - Son uzantı izinli olsa bile aradaki parçalardan biri çalıştırılabilir bir uzantıysa (`kabuk.php.jpg`, `a.asp:.png`) dosya reddedilir. Diskteki ad zaten rastgele ve uzantısızdır; bu kural dosya bir gün özgün adıyla yanlış ayarlı bir sunucuya konursa diye vardır.
  - `RejectedException` mesajı kullanıcıya gösterilebilir: Türkçedir, yol ya da sunucu ayrıntısı içermez, istemcinin yazdığı garip karakterleri yansıtmaz.
  - Bu denetim yalnız ada bakar. İçeriğin gerçekten o türde olduğunu imza denetimi söyler.
- **İmza denetimi:** `Aktar\Inspect\Signature` karantinadaki dosyanın içeriğine (`finfo`) bakar ve uzantıyla karşılaştırır.

  ```php
  try {
      $uzanti = Extension::check($config, $f['name']);
      $dosya = $karantina->storeUpload($f['tmp_name'], $f['name']);
      $tur = Signature::check($dosya->path, $uzanti, $f['name']);              // "image/png"
  } catch (RejectedException $e) {
      $e->reason;        // "signature_mismatch" ya da "signature_executable"
      $e->getMessage();  // "Dosyanın adı .jpg ama içeriği PNG görseli. Doğru uzantıyla (.png) yeniden kaydedip yükle."
  }
  ```

  - Her uzantının kabul ettiği türler `Signature::TYPES` tablosundadır. Tabloda olmayan bir uzantıya izin verdiysen türünü `$extraTypes` ile bildir; yoksa `ConfigurationException` atılır.
  - İçerik izinli başka bir türse mesaj doğru uzantıyı önerir (`.jpg` adlı PNG için `.png`).
  - Çalıştırılabilir içerik (PHP, kabuk betiği, ELF, Windows programı) uzantısı ne olursa olsun reddedilir.
  - libmagic yalnız dosyanın başına bakar. Bu yüzden her dosya baştan sona `<?php` ve `__halt_compiler` (phar kökü) için taranır; metin türlerinde (`txt`, `csv`, `json`, `md`, `xml`, `svg`) ayrıca `<?=` aranır.
  - Çok kimlikli (polyglot) dosyalar da böyle yakalanır: gerçek bir GIF başlığının ardına, JPEG yorumuna, PNG metin parçasına ya da PDF'in içine gizlenmiş PHP. **Bilinen sınır:** İkili dosyalarda kısa etiketler (`<?=`, `short_open_tag` açıksa `<?`) aranmaz, çünkü üç baytlık dizi büyük bir görselde rastlantıyla çıkar (1 MB'lık bir JPEG'de yaklaşık %6 olasılıkla). Yani sonuna `<?=` ile kod eklenmiş bir GIF ya da JPEG imzadan geçer. Diskteki ad rastgele ve uzantısız olduğu, dosya da web kökünün dışında durduğu sürece bu kod çalışmaz. Ama dosya bir gün PHP olarak yorumlanan bir yere konursa ya da `include` edilirse çalışır. Kesin çözüm görselin yeniden kodlanmasıdır (yol haritasında).
  - İmza "içerik şu türe benziyor" der, "zararsız" demez: SVG'deki betik, PDF'deki JavaScript ve arşivlerin içi burada denetlenmez, sıkıştırılmış içerik açılmaz. Bunlar ileriki adımların (HTML/PDF denetimi, görsel temizleme, ClamAV) işi.
- **Saldırı derlemi:** `tests/SaldiriTest.php`, ad ve içerik denetimini art arda çalıştırıp bilinen yükleme saldırılarını dener. Çift uzantı (`kabuk.php.jpg`, `kabuk.pHp5.png`, `kabuk.phar.gif`), NUL baytı ve yazıyla `%00`, IIS noktalı virgülü (`kabuk.asp;.jpg`), NTFS akışı (`kabuk.php::$DATA.jpg`), bölünmez boşluk, sağdan sola işaret, tam genişlik nokta, görsel adlı betikler ve PHP gizlenmiş GIF/JPEG/PNG/PDF dosyaları denenir. Zararsız karşı örnekler de var (`notlar.php-dersi.txt`, yorumunda `<?=` geçen JPEG); yanlışlıkla reddedilmemeleri gerekir.
- **Boyut sınırı ve PHP yükleme hataları:** `Aktar\Inspect\Size` PHP'nin hata kodlarını ve boyut sınırlarını kullanıcıya gösterilebilir Türkçe hatalara çevirir.

  ```php
  try {
      Size::checkPostOverflow($_SERVER, $_FILES, $_POST);          // post_max_size aşıldıysa $_FILES boş gelir
      $f = $_FILES['belge'];
      Size::checkUploadError($config, $f['error'], $f['name']);     // UPLOAD_ERR_*
      Size::checkFile($config, $f['size'], $f['name']);             // boş mu, sınırı aşıyor mu
  } catch (RejectedException $e) {
      if ($e->isServerFault()) {
          error_log('[aktar] ' . $e->detail);                       // ör. "UPLOAD_ERR_NO_TMP_DIR: geçici dizin yok"
      }
      echo $e->getMessage();                                        // "Dosya çok büyük. En çok 10 MB olabilir."
  }
  ```

  | PHP kodu | `reason` | Kullanıcının gördüğü |
  | --- | --- | --- |
  | `UPLOAD_ERR_INI_SIZE`, `UPLOAD_ERR_FORM_SIZE` | `too_large` | Dosya çok büyük. En çok 10 MB olabilir. |
  | `UPLOAD_ERR_PARTIAL` | `partial` | Dosya yarım geldi; bağlantı kesilmiş olabilir. Yeniden dene. |
  | `UPLOAD_ERR_NO_FILE` | `no_file` | Dosya seçilmedi. |
  | `UPLOAD_ERR_NO_TMP_DIR`, `UPLOAD_ERR_CANT_WRITE`, `UPLOAD_ERR_EXTENSION`, bilinmeyen | `server_error` | Sunucu dosyayı şu an alamıyor. Biraz sonra yeniden dene. |

  - Mesajdaki sınır her zaman gerçekten geçerli olan sınırdır: `max_file_size`, `upload_max_filesize` ve `post_max_size` değerlerinin en küçüğü.
  - Sunucu kaynaklı hatalarda kullanıcıya teknik ayrıntı gösterilmez; ayrıntı `detail` alanındadır ve günlüğe yazılmalıdır.
  - `post_max_size` aşılınca PHP gövdeyi hiç okumaz ve hata kodu da vermez: `$_POST` ile `$_FILES` boş gelir. `checkPostOverflow()` bunu `CONTENT_LENGTH`'ten tanır.
  - `checkBatch()` bir istekteki dosya sayısını (`max_files`) ve toplam boyutu (`max_total_size`) denetler. Boş dosya (`empty`) da reddedilir.
- **Denetim hattı:** `Aktar\Pipeline\Pipeline` bütün adımları sırayla çalıştırır ve her dosya için ayrı bir sonuç döner. Bir dosyanın reddi ötekileri durdurmaz; reddedilen dosya karantinadan silinir.

  ```php
  use Aktar\Pipeline\Pipeline;

  $report = (new Pipeline($config))->handleRequest('dosya', $_FILES, $_SERVER, $_POST);

  foreach ($report->logLines() as $line) {
      error_log($line);                    // ayrıntı yalnız günlüğe
  }
  http_response_code($report->httpStatus());
  echo json_encode($report->toArray(), JSON_UNESCAPED_UNICODE);   // yol, özet, ayrıntı içermez
  ```

  Aşamalar ucuzdan pahalıya: istek (gövde, sayı, toplam) → `yükleme` → `ad` → `boyut` → `karantina` → `imza` → `withStage()` ile eklenenler (ör. `görsel`). İçeriği değiştiren aşama `$inspection->replaceContent($baytlar)` çağırır: yeni içerik karantinaya aynı denetimlerle yazılır, eskisi silinir. Eklenen aşama `Aktar\Pipeline\Stage` arayüzünü uygular; `RejectedException` atarak reddeder ya da `notes`'a not düşer. Beklenmedik bir hata dosyayı `server_error` ile reddeder; `ConfigurationException` ise yutulmaz.

  Rapor durumu `accepted`, `partial` ya da `rejected`tir. HTTP kodu, kullanıcının düzeltebileceği nedeni sunucu hatasından önce söyler (biri uzantı, biri sunucu hatasıyla düşerse 415). Ret nedenlerinin tamamı `Aktar\Reasons::ALL` kataloğundadır (HTTP kodu, kısa başlık, kullanıcı düzeltebilir mi).
- **Kayıt (günlük):** Hat her sonucu `Aktar\Log\Logger` arayüzüne bir olay olarak yazar. Kitaplık başka pakete bağımlı değildir; hazır kayıtçılar:

  | Kayıtçı | Ne yapar |
  | --- | --- |
  | `JsonLinesLogger` | Her olay tek satırda bir JSON nesnesi (`jq`, Loki, Vector doğrudan okur). Eş zamanlı istekler kilitle sıraya girer, boyut sınırında döndürülür (`.1`, `.2`…). |
  | `PsrBridge` | Monolog, Laravel gibi PSR-3 kayıtçılarına iletir (psr/log'a bağımlı olmadan, yöntem adıyla). |
  | `MemoryLogger`, `NullLogger` | Testler için bellekte tutar / hiçbir şey yazmaz (öntanımlı). |

  ```php
  use Aktar\Log\JsonLinesLogger;

  $log = new JsonLinesLogger('/var/log/uygulama/aktar.jsonl', maxBytes: 10 * 1024 * 1024, keep: 5, config: $config);
  $report = (new Pipeline($config))->withLogger($log)->handleRequest('dosya', $_FILES, $_SERVER, $_POST);
  ```

  ```json
  {"time":"2026-12-24T21:04:05.120+00:00","level":"info","event":"file.accepted","request":"9f2c41d07ab3e815","ip":"203.0.113.0","name":"tatil.jpg","duration_ms":3.1,"id":"5c0e…","type":"image/jpeg","size":48213,"sha256":"…"}
  {"time":"2026-12-24T21:04:05.124+00:00","level":"warning","event":"file.rejected","request":"9f2c41d07ab3e815","ip":"203.0.113.0","name":"resim.jpg","duration_ms":0.4,"reason":"signature_executable","stage":"imza","size":13,"detail":"…"}
  ```

  - Olaylar: `file.accepted` (`info`), `file.rejected` (`warning`; sunucu kaynaklıysa `error`), `request.rejected` (sayı, toplam boyut, gövde sınırı, dosya yok).
  - Bir isteğin bütün satırları ve yanıttaki `request` alanı aynı kimliği taşır; kullanıcı destek isterken bu kimliği verir.
  - IP adresi kısaltılarak yazılır: IPv4'ün son baytı, IPv6'nın /48'den sonrası sıfırlanır (KVKK'da veri en aza indirme). `process($girdiler, context: ['user' => $id])` ile her satıra kendi alanlarını eklersin.
  - Satır enjeksiyonu olmaz: istemci adındaki satır sonu ve denetim karakterleri JSON'da kaçırılır, geçersiz UTF-8 yerine U+FFFD yazılır.
  - Kayıt yazılamazsa (disk dolu, izin) yükleme bozulmaz: sorun PHP'nin hata günlüğüne bir kez yazılır, `lastError()` ile okunur. Yanlış kurulum ise hemen `ConfigurationException` atar: göreli yol, olmayan dizin, web kökünün içindeki dosya, çalıştırılabilir dosya izni.
- **Sürükle-bırak alanı:** `Aktar\Ui\Dropzone` alanın HTML'ini ayarlardan üretir, görünümü `frontend/aktar.css` verir.

  ```php
  echo Dropzone::render($config, [
      'action' => '/yukle',
      'field'  => 'dosyalar',                                   // birden çok dosyada "dosyalar[]"
      'csrf'   => ['name' => '_token', 'value' => $belirtec],
      'report' => $rapor ?? null,                               // önceki gönderimin sonucu
  ]);
  ```

  - JavaScript olmadan da çalışır. Gerçek `<input type="file">` alanın tamamını saydam olarak kaplar; dosya alanın neresine bırakılırsa tarayıcı onu bu girdiye koyar. Tıklamak ya da `Enter`/`Boşluk` dosya seçiciyi açar. Seçim yapılınca alan görünümü değişir (girdi `required`, CSS `:valid` durumuna bakar).
  - `accept`, ipucu metni ("JPG, PDF ve PNG · dosya başına en çok 8 MB · en çok 5 dosya") ve betiğin önceden uygulayacağı `data-*` sınırları aynı `Config`'ten gelir. Dosya sınırı php.ini'deki `upload_max_filesize` ve `post_max_size` ile, toplam sınır `post_max_size` ile kısılır; yani alanda yazan, sunucunun gerçekten kabul ettiğidir.
  - `report` verilirse sunucuda dosya başına sonuç listesi ve özet (`role="status"` ya da `alert`) çizilir. İstemciden gelen adlar ve bütün metinler kaçırılır.
  - Betik için satır şablonu (`<template>`): ad, boyut, `<progress>` ilerleme çubuğu, not, "Yeniden dene" ve 44 piksellik "Kaldır" düğmesi. Durumlar `data-durum` ile: alan `bos`/`surukleniyor`/`yukleniyor`/`tamam`/`kismen`/`hata`, satır `bekliyor`/`yukleniyor`/`tamam`/`reddedildi`/`iptal`.
  - Betik `frontend/aktar.js` (bağımlılıksız ES modülü) sayfadaki her `[data-aktar]` alanı kendiliğinden bağlar:

    ```html
    <link rel="stylesheet" href="/aktar/aktar.css">
    <script type="module" src="/aktar/aktar.js"></script>
    ```

    Seçilen ya da bırakılan dosyalar listeye eklenir; birkaç seçimde birikir. Uzantı, boyut, adet ve toplam sınırı tarayıcıda önceden denetlenir, takılan dosya nedeniyle birlikte gösterilir ve gönderilmez (`frontend/kurallar.js`, sunucunun mesajlarıyla aynı dilde). Asıl karar yine sunucudadır. **Yükle** ile her dosya kendi isteğinde gönderilir (aynı anda en çok 2) ve satırında yüzdeli ilerleme çubuğu dolar; gövde gidince çubuk belirsize döner ("Denetleniyor…"), çünkü karantina ve imza denetimi sunucuda sürüyor. Sunucu `Accept: application/json` isteğine `Report::toArray()` döndürür (yukarıdaki hat örneği); sonuç satıra, genel durum özete yazılır. Formdaki öteki alanlar (CSRF belirteci gibi) her istekle gider. Bitince `aktar:dosya` ve `aktar:bitti` olayları yayılır.

    Gönderimdeki dosya satırındaki × ile iptal edilir; gönderim sürerken **Yükle** düğmesi **Durdur** olur ve süren bütün istekleri keser (sıradakiler bekler, yeniden **Yükle** ile devam edilir). Bağlantı kopması, zaman aşımı ve 408/429/500/502/503/504 gibi geçici hatalarda dosya kendiliğinden iki kez daha gönderilir: 1 ve 3 saniye sonra, sunucu `Retry-After` verdiyse o kadar sonra (en çok 30 saniye). Olmazsa, iptal edildiyse ya da sunucu `server_error` döndürdüyse satırda **Yeniden dene** çıkar. İçerik yüzünden reddedilen dosyada (imza, uzantı, boyut) bu düğme çıkmaz; aynı dosya aynı nedenle yine reddedilir.
  - Renk, köşe ve boşluk `--aktar-*` değişkenleridir. Açık ve koyu tema `prefers-color-scheme` ile gelir, `data-tema="koyu"` ya da `"acik"` ile zorlanır. Klavye odağı görünür; azaltılmış hareket, yüksek karşıtlık ve zorunlu renk kipleri desteklenir.
- **Örnek uygulama:** [`examples/basit/`](examples/basit/) baştan sona çalışan tek sayfalık bir yükleme sitesidir: alan, karantina, denetim hattı, JSON Lines kaydı, hedefe taşıma ve yüklenenlerin listesi.

  ```bash
  composer install
  php -d upload_max_filesize=5M -d post_max_size=13M \
      -S 127.0.0.1:8080 -t examples/basit/public examples/basit/public/index.php
  ```

  - `ayarlar.php` bütün yazılabilir dizinleri web kökünün dışına, `examples/basit/var/` altına koyar (`karantina/`, `dosyalar/`, `kayit.jsonl`, `liste.json`). `AKTAR_ORNEK_VAR` ile başka bir dizin verilebilir.
  - `public/index.php` tek giriş noktasıdır: oturum ve CSRF belirteci, `POST /yukle` (JSON ya da HTML yanıt), `GET /liste` ve `GET /dosya/{kimlik}`. Kabul edilen dosya kimliğiyle `dosyalar/` dizinine taşınır, adı ve türü kilitli bir `liste.json`'a yazılır. Dosyalar betik çalıştırılamayacak biçimde sunulur: `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox`, görsel olmayanlar `attachment`.
  - `-d` seçenekleri php.ini sınırlarını ayarlardaki 5 MB'a çeker. Verilmezse alan, PHP'nin varsayılanı olan 2 MB'ı gösterir; alanda yazan sunucunun gerçekten kabul ettiğidir.
  - `tests/OrnekUygulamaTest.php` örneği `php -S` ile geçici bir dizinde başlatıp gerçek HTTP istekleriyle sınar: CSRF'siz gönderim, kısmi kabul, ret nedenleri, kayıt satırları, liste ve dosyanın güvenli başlıklarla geri okunması.
- **Sunucu ayarları:** Yükleme dizininde PHP'nin çalışmaması için Apache ve Nginx örnek yapılandırmaları birlikte gelecek.

## Yapı

Planlanan dosya yapısı:

```text
aktar/
├─ frontend/        sürükle-bırak bileşeni: aktar.css, aktar.js, kurallar.js (saf, node:test ile sınanır)
├─ src/             PHP 8.2+ kitaplığı
│  ├─ Config.php    ayarlar ve değiştirilemez güvenlik kuralları
│  ├─ Support/      bayt büyüklükleri, yol çözümleme
│  ├─ Reasons.php   ret nedenleri kataloğu
│  ├─ Pipeline/     denetim hattı, aşamalar, sonuç ve rapor
│  ├─ Log/          kayıt arayüzü, JSON Lines günlüğü, PSR-3 köprüsü, IP kısaltma
│  ├─ Upload/       karantina, $_FILES düzleştirme
│  ├─ Ui/           sürükle-bırak alanının HTML'i (Dropzone)
│  ├─ Inspect/      uzantı, boyut ve imza (hazır), antivirüs denetimleri
│  ├─ Sanitize/     tür başına temizleyiciler
│  └─ Import/       hedefe taşıma ve kayıt
├─ examples/basit/  çalışan küçük bir örnek uygulama (php -S ile)
├─ ops/             Apache ve Nginx örnek yapılandırmaları
└─ tests/           PHPUnit
```

Geliştirme için PHP 8.2+ (`fileinfo`; görseller için `gd`) ve Composer gerekir:

```bash
git clone https://github.com/AliZafer0/aktar.git
cd aktar
composer install
composer test      # PHPUnit
composer lint      # php -l
node --test frontend/test/*.test.js   # tarayıcı kuralları (Node 20+)
```

Testler her gönderimde GitHub Actions'ta PHP 8.2, 8.3 ve 8.4 ile çalışır.

Yol haritası:

- [x] Depo iskeleti: Composer paketi, PSR-4, PHPUnit, GitHub Actions
- [x] Yapılandırma nesnesi: dizinler, sınırlar, uzantılar, izinler
- [x] Karantina: web kökü dışına, rastgele adla, çalıştırma izni olmadan yazma
- [x] Uzantı izin listesi
- [x] Boyut sınırı ve PHP yükleme hatalarının çevrilmesi
- [x] İmza denetimi
- [x] Çift uzantı ve çok kimlikli dosya testleri
- [x] Denetim hattı ve ret nedenleri
- [x] Kayıt arayüzü ve JSON günlük
- [x] Sürükle-bırak arayüz: çoklu dosya ve ilerleme çubuğu
- [x] İptal ve yeniden deneme
- [x] Görsel temizleme (meta veri atma, yeniden kodlama)
- [x] ClamAV entegrasyonu (clamd soketi, EICAR testi, tarayıcı yoksa reddet ya da atla)
- [x] HTML temizleme (izin listesi)
- [ ] PDF denetimi
- [ ] Composer paketi, belgeler ve örnek uygulama
- [ ] Sürüm 0.1.0

## Emek

- Kod **[MIT](LICENSE)** lisanslıdır; dilediğin gibi kullan, değiştir, paylaş.
- Fikir ve öneriler için [Issues](https://github.com/AliZafer0/aktar/issues) açık.
- Planlanan dış araçlar isteğe bağlıdır ve komut düzeyinde çağrılır: [ClamAV](https://www.clamav.net) (GPL-2.0).

<div align="center">
<br>
<sub>tane tane süzülecek</sub>
</div>

<!--
   ┌───────────────────────────┐
   │  S  ·  A  ·  Y  ·  E      │
   │  Sahne Atölye Yapı Emek   │
   └───────────────────────────┘
-->
