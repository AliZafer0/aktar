/**
 * Sürükle-bırak alanının saf kuralları: DOM'a dokunmaz, Node'da test edilir.
 *
 * Buradaki denetimler yalnız kullanıcıyı boşuna beklememek içindir. Asıl karar sunucudadır
 * (Aktar\Pipeline); tarayıcıda geçen dosya sunucuda yine reddedilebilir.
 */

/** PHP tarafındaki Bytes::format ile aynı: 1024 tabanı, Türkçe ondalık virgül. */
export function boyutYaz(bayt) {
  const birimler = [
    ['GB', 1073741824],
    ['MB', 1048576],
    ['KB', 1024],
  ];
  for (const [birim, boy] of birimler) {
    if (bayt >= boy) {
      const n = bayt / boy;
      const yuvarla = n < 10 ? Math.round(n * 10) / 10 : Math.round(n);
      return `${String(yuvarla).replace('.', ',')} ${birim}`;
    }
  }
  return `${bayt} B`;
}

/**
 * Son noktadan sonrası, küçük harf. Sondaki nokta ve boşluklar sayılmaz ("a.php. " → "php").
 * Uzantı yoksa boş dize.
 */
export function uzanti(ad) {
  const temiz = String(ad).replace(/[\s.]+$/u, '');
  const nokta = temiz.lastIndexOf('.');
  return nokta > 0 ? temiz.slice(nokta + 1).toLocaleLowerCase('en') : '';
}

/** Kapsayıcının data-* özniteliklerinden sınırlar. Eksik ya da bozuk değer "sınır yok" sayılır. */
export function sinirlar(veri) {
  const sayi = (v) => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0 ? n : Infinity;
  };
  return {
    enBuyuk: sayi(veri.enBuyuk),
    toplam: sayi(veri.toplam),
    adet: sayi(veri.adet),
    uzantilar: String(veri.uzantilar ?? '')
      .split(',')
      .map((u) => u.trim().toLowerCase())
      .filter(Boolean),
  };
}

const okunur = (u) => ({ jpg: 'JPG', jpeg: 'JPEG', md: 'Markdown', txt: 'TXT' })[u] ?? u.toUpperCase();

/** "JPG, PDF ve PNG" (PHP'deki Dropzone::typeList ile aynı). */
export function turListesi(uzantilar) {
  const adlar = [...new Set(uzantilar.map(okunur))];
  if (adlar.length < 2) return adlar[0] ?? '';
  return `${adlar.slice(0, -1).join(', ')} ve ${adlar.at(-1)}`;
}

/**
 * Kuyruğa eklenecek dosyaları denetler.
 *
 * @param {{name: string, size: number}[]} dosyalar  yeni gelenler, geliş sırasıyla
 * @param {{adet: number, toplam: number}} mevcut    kuyrukta zaten duran (reddedilmemiş) dosyalar
 * @param {ReturnType<typeof sinirlar>} s
 * @returns {{dosya: object, hata: string|null, neden: string|null}[]} her dosya için sonuç
 *
 * Sıra önemlidir: sayı ve toplam sınırı aşıldığında önce gelenler kabul edilir, sonrakiler reddedilir.
 * Reddedilen dosya sayıya ve toplama katılmaz.
 */
export function denetle(dosyalar, mevcut, s) {
  let adet = mevcut.adet;
  let toplam = mevcut.toplam;
  return dosyalar.map((dosya) => {
    const sonuc = (neden, hata) => ({ dosya, neden, hata });
    const u = uzanti(dosya.name);
    if (!u) return sonuc('extension_missing', `Dosyanın uzantısı yok. Alınan türler: ${turListesi(s.uzantilar)}.`);
    if (s.uzantilar.length && !s.uzantilar.includes(u)) {
      return sonuc(
        'extension_not_allowed',
        `“.${u}” uzantılı dosyalar alınmıyor. Alınan türler: ${turListesi(s.uzantilar)}.`,
      );
    }
    if (dosya.size === 0) return sonuc('empty', 'Dosya boş.');
    if (dosya.size > s.enBuyuk) {
      return sonuc('too_large', `Dosya ${boyutYaz(dosya.size)}; en çok ${boyutYaz(s.enBuyuk)} olabilir.`);
    }
    if (adet + 1 > s.adet) return sonuc('too_many', `En çok ${s.adet} dosya yükleyebilirsin.`);
    if (toplam + dosya.size > s.toplam) {
      return sonuc('total_too_large', `Toplam boyut ${boyutYaz(s.toplam)} sınırını aşıyor.`);
    }
    adet += 1;
    toplam += dosya.size;
    return sonuc(null, null);
  });
}

/** Geçici sayılan durum kodları: bağlantı kopması, zaman aşımı, sunucu yükü, vekil hataları. */
const GECICI = new Set([0, 408, 429, 500, 502, 503, 504]);

/** Kendiliğinden yeniden deneme sayısı (ilk denemeden sonra). */
export const OTOMATIK_DENEME = 2;

/**
 * Sunucunun JSON yanıtını (Report::toArray) tek dosyanın sonucuna çevirir.
 * Yanıt beklenen biçimde değilse genel bir hata döner; sunucunun HTML hata sayfası gösterilmez.
 *
 * gecici: aynı dosya biraz sonra yeniden gönderilirse geçebilir (bağlantı, yük); kendiliğinden yeniden denenir.
 * tekrar: kullanıcıya "Yeniden dene" sunulur. İçerik yüzünden reddedilen dosyada ikisi de yanlıştır:
 * aynı dosya aynı nedenle yine reddedilir.
 *
 * @returns {{durum: 'tamam'|'reddedildi', not: string, kimlik?: string, gecici: boolean, tekrar: boolean}}
 */
export function yanitOku(status, govde) {
  let veri = null;
  try {
    veri = typeof govde === 'string' ? JSON.parse(govde) : govde;
  } catch {
    veri = null;
  }
  const red = (not, gecici, tekrar = gecici) => ({ durum: 'reddedildi', not, gecici, tekrar });
  const dosya = veri && Array.isArray(veri.files) ? veri.files[0] : null;
  if (dosya?.status === 'accepted') return { durum: 'tamam', not: 'Yüklendi', kimlik: dosya.id, gecici: false, tekrar: false };
  if (dosya?.status === 'rejected') {
    // sunucu kendi hatasıyla düşürdüyse dosyada sorun yoktur: el ile yeniden denenebilir
    return red(String(dosya.message ?? 'Dosya alınmadı.'), false, dosya.reason === 'server_error');
  }
  const gecici = GECICI.has(status);
  if (veri && typeof veri.message === 'string' && veri.message) return red(veri.message, gecici);
  if (status === 413) return red('Dosya sunucunun kabul ettiğinden büyük.', false);
  if (status === 0) return red('Bağlantı koptu.', true);
  if (status === 429) return red('Sunucu şu an çok istek alıyor.', true);
  return red(`Sunucu yanıt vermedi (${status}).`, gecici, true);
}

/**
 * Kendiliğinden yeniden denemeden önce beklenecek süre (ms). Sunucu Retry-After verdiyse o (en çok 30 sn),
 * yoksa 1, 3, 9… saniye.
 */
export function bekleme(deneme, retryAfter = null) {
  const sn = Number(retryAfter);
  if (retryAfter !== null && retryAfter !== '' && Number.isFinite(sn) && sn >= 0) return Math.min(30, sn) * 1000;
  return Math.min(30000, 1000 * 3 ** Math.max(0, deneme - 1));
}

/** Özet cümlesi; Aktar\Ui\Dropzone'un sunucuda yazdığıyla aynı kalıp. */
export function ozet({ toplam, tamam, reddedildi, suruyor }) {
  if (toplam === 0) return '';
  if (suruyor > 0) {
    return tamam === 0 ? `${suruyor} dosya yükleniyor.` : `${toplam} dosyadan ${tamam} tanesi yüklendi, ${suruyor} tanesi sürüyor.`;
  }
  if (reddedildi === 0) return toplam === 1 ? 'Dosya yüklendi.' : `${toplam} dosyanın hepsi yüklendi.`;
  if (tamam === 0) return toplam === 1 ? 'Dosya yüklenemedi.' : 'Dosyaların hiçbiri yüklenemedi.';
  return `${toplam} dosyadan ${tamam} tanesi yüklendi; ötekilerin nedeni aşağıda.`;
}
