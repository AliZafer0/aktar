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

> **Durum:** Aktar geliştirme aşamasında. Depoda bugün kitaplığın iskeleti (Composer paketi, PHPUnit, sürekli tümleştirme) ve tasarım var; hat adım adım ekleniyor. Değişiklikler [CHANGELOG](CHANGELOG.md)'da.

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
- **Antivirüs:** ClamAV, `clamd` soketi üzerinden çağrılır. Kurulu değilse bu adım atlanır ve kayda yazılır.
- **Görseller:** Yeniden kodlanır. Böylece dosyanın içine gizlenmiş fazladan veri (hem görsel hem betik gibi davranan dosyalar, gömülü kod) atılmış olur.
- **Sunucu ayarları:** Yükleme dizininde PHP'nin çalışmaması için Apache ve Nginx örnek yapılandırmaları birlikte gelecek.

## Yapı

Planlanan dosya yapısı:

```text
aktar/
├─ frontend/        sürükle-bırak bileşeni (HTML, CSS, JS modülleri)
├─ src/             PHP 8.2+ kitaplığı
│  ├─ Upload/       yükleme ve karantina
│  ├─ Inspect/      uzantı, imza, boyut, antivirüs denetimleri
│  ├─ Sanitize/     tür başına temizleyiciler
│  └─ Import/       hedefe taşıma ve kayıt
├─ examples/        çalışan küçük bir örnek uygulama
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
```

Testler her gönderimde GitHub Actions'ta PHP 8.2, 8.3 ve 8.4 ile çalışır.

Yol haritası:

- [x] Depo iskeleti: Composer paketi, PSR-4, PHPUnit, GitHub Actions
- [ ] Karantina, uzantı ve imza denetimi, boyut sınırı
- [ ] Sürükle-bırak arayüz ve ilerleme
- [ ] Görsel temizleme (meta veri atma, yeniden kodlama)
- [ ] ClamAV entegrasyonu
- [ ] HTML ve PDF denetimi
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
