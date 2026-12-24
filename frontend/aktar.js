/**
 * Aktar sürükle-bırak bileşeninin betiği. Bağımlılık yok; ES modülü.
 *
 *   <link rel="stylesheet" href="/aktar/aktar.css">
 *   <script type="module" src="/aktar/aktar.js"></script>
 *
 * Sayfadaki her [data-aktar] kendiliğinden bağlanır (Aktar\Ui\Dropzone::render işaretlemesi).
 * Betik yüklenmezse form JavaScript'siz hâliyle çalışmayı sürdürür.
 *
 * Akış: dosyalar seçilir ya da bırakılır → tarayıcıda ön denetim (uzantı, boyut, adet, toplam) →
 * listede satır → "Yükle" ile her dosya kendi isteğinde gönderilir (aynı anda en çok 2), satırında
 * ilerleme çubuğu. Gövde gidince çubuk belirsize döner: sunucu karantina ve imza denetimini yapıyor.
 * Sunucu Report::toArray biçiminde JSON döner (istek "Accept: application/json" taşır).
 *
 * Gönderimdeki dosya satırındaki × ile iptal edilir; "Durdur" hepsini keser, sıradakiler bekler.
 * Bağlantı ve sunucu yükü gibi geçici hatalarda dosya kendiliğinden yeniden gönderilir (1, 3 sn sonra;
 * sunucu Retry-After verdiyse o kadar). Olmazsa, ya da iptal edildiyse satırda "Yeniden dene" çıkar.
 * İçerik yüzünden reddedilen dosya yeniden denenmez: aynı nedenle yine reddedilir.
 *
 * Olaylar (kapsayıcıda, kabarcıklanır):
 *   aktar:dosya   bir dosya bitti   detail: {ad, durum: 'tamam'|'reddedildi', not, kimlik?}
 *   aktar:bitti   kuyruk boşaldı    detail: {tamam, reddedildi}
 */

import { bekleme, boyutYaz, denetle, OTOMATIK_DENEME, ozet, sinirlar, yanitOku } from './kurallar.js';

const AYNI_ANDA = 2;

/** @param {HTMLElement} kok [data-aktar] kapsayıcı */
export function bagla(kok) {
  if (kok.aktar) return kok.aktar;
  const alan = kok.querySelector('.aktar-alan');
  const girdi = kok.querySelector('.aktar-girdi');
  const liste = kok.querySelector('.aktar-liste');
  const sablon = kok.querySelector('template.aktar-sablon');
  const gonder = kok.querySelector('.aktar-gonder');
  const form = kok instanceof HTMLFormElement ? kok : kok.closest('form');
  if (!alan || !girdi || !liste || !sablon) return null;

  const s = sinirlar(kok.dataset);
  const adres = (form?.getAttribute('action') || location.href);
  const alanAdi = girdi.name;
  /** @type {{dosya: File, satir: HTMLLIElement, durum: string, xhr?: XMLHttpRequest}[]} */
  const kuyruk = [];
  let suren = 0;
  let durdu = false; // "Durdur"dan sonra yeni gönderim başlamaz, ta ki yeniden "Yükle"ye basılana dek

  // Dosyalar artık kuyrukta tutulur; girdi yalnız seçici olarak kalır.
  girdi.required = false;
  girdi.removeAttribute('name');
  kok.dataset.js = '';

  // Sunucunun önceki gönderimden çizdiği sonuçlar yeni seçimle karışmasın.
  const eskiOzet = kok.querySelector('.aktar-ozet');
  let ozetP = eskiOzet ?? document.createElement('p');
  if (!eskiOzet) {
    ozetP.className = 'aktar-ozet';
    ozetP.hidden = true;
    liste.before(ozetP);
  }
  ozetP.setAttribute('role', 'status');
  ozetP.setAttribute('aria-live', 'polite');
  let sunucuSatirlari = [...liste.children];

  const durumAyarla = (d) => {
    alan.dataset.durum = d;
  };

  function ekle(dosyalar) {
    if (!dosyalar.length) return;
    if (sunucuSatirlari.length) {
      sunucuSatirlari.forEach((l) => l.remove());
      sunucuSatirlari = [];
      ozetP.hidden = true;
    }
    const canli = kuyruk.filter((k) => k.durum !== 'reddedildi' && k.durum !== 'iptal');
    const mevcut = { adet: canli.length, toplam: canli.reduce((t, k) => t + k.dosya.size, 0) };
    for (const { dosya, hata } of denetle(dosyalar, mevcut, s)) {
      const satir = sablon.content.firstElementChild.cloneNode(true);
      satir.querySelector('.aktar-ad').textContent = dosya.name;
      satir.querySelector('.aktar-ad').title = dosya.name;
      satir.querySelector('.aktar-boyut').textContent = boyutYaz(dosya.size);
      const oge = { dosya, satir, durum: hata ? 'reddedildi' : 'bekliyor' };
      notYaz(oge, hata ?? 'Sırada');
      satir.dataset.durum = oge.durum;
      const kaldir = satir.querySelector('.aktar-kaldir');
      kaldir.setAttribute('aria-label', `${dosya.name} dosyasını kaldır`);
      kaldir.addEventListener('click', () => (oge.durum === 'yukleniyor' ? iptalEt(oge) : cikar(oge)));
      satir.querySelector('.aktar-yeniden')?.addEventListener('click', () => yenidenDene(oge));
      kuyruk.push(oge);
      liste.append(satir);
    }
    liste.hidden = false;
    yenile();
  }

  function cikar(oge) {
    const i = kuyruk.indexOf(oge);
    const sonraki = oge.satir.nextElementSibling?.querySelector('.aktar-kaldir') ?? oge.satir.previousElementSibling?.querySelector('.aktar-kaldir');
    if (i >= 0) kuyruk.splice(i, 1);
    oge.satir.remove();
    (sonraki ?? girdi).focus();
    if (!kuyruk.length) liste.hidden = true;
    yenile();
  }

  function notYaz(oge, metin) {
    oge.satir.querySelector('.aktar-not').textContent = metin;
  }

  /** Satırın durumu; × düğmesinin anlamı ve "Yeniden dene" buna göre değişir. */
  function durumYaz(oge, durum, { tekrar = false } = {}) {
    oge.durum = durum;
    oge.satir.dataset.durum = durum;
    const kaldir = oge.satir.querySelector('.aktar-kaldir');
    kaldir.setAttribute('aria-label', durum === 'yukleniyor' ? `${oge.dosya.name} yüklemesini iptal et` : `${oge.dosya.name} dosyasını kaldır`);
    kaldir.title = durum === 'yukleniyor' ? 'İptal et' : 'Kaldır';
    const yeniden = oge.satir.querySelector('.aktar-yeniden');
    if (yeniden) {
      yeniden.hidden = !(durum === 'iptal' || (durum === 'reddedildi' && tekrar));
      yeniden.setAttribute('aria-label', `${oge.dosya.name} dosyasını yeniden gönder`);
    }
  }

  /** Gönderimi keser: istek iptal edilir, bekleyen yeniden deneme kalkar. */
  function iptalEt(oge, { siradakiler = true } = {}) {
    if (oge.durum !== 'yukleniyor') return;
    clearTimeout(oge.zaman);
    const xhr = oge.xhr;
    oge.xhr = null; // abort olayı bitir()'i çağırmasın
    xhr?.abort();
    durumYaz(oge, 'iptal');
    notYaz(oge, 'İptal edildi');
    suren -= 1;
    oge.satir.querySelector('.aktar-yeniden')?.focus();
    if (siradakiler) baslat();
  }

  function yenidenDene(oge) {
    if (oge.durum !== 'iptal' && oge.durum !== 'reddedildi') return;
    oge.deneme = 0;
    durumYaz(oge, 'bekliyor');
    notYaz(oge, 'Sırada');
    durdu = false;
    baslat();
  }

  function durdur() {
    durdu = true;
    for (const k of kuyruk) if (k.durum === 'yukleniyor') iptalEt(k, { siradakiler: false });
    baslat(); // yeni gönderim başlatmaz; yalnız özeti yeniler ve aktar:bitti olayını yollar
  }

  function yenile() {
    const sayim = { toplam: 0, tamam: 0, reddedildi: 0, suruyor: 0, bekliyor: 0 };
    for (const k of kuyruk) {
      if (k.durum === 'iptal') continue;
      sayim.toplam += 1;
      if (k.durum === 'tamam') sayim.tamam += 1;
      else if (k.durum === 'reddedildi') sayim.reddedildi += 1;
      else if (k.durum === 'yukleniyor') sayim.suruyor += 1;
      else sayim.bekliyor += 1;
    }
    if (gonder) {
      gonder.disabled = suren === 0 && sayim.bekliyor === 0;
      gonder.textContent = suren > 0 ? 'Durdur' : sayim.bekliyor > 1 ? `${sayim.bekliyor} dosyayı yükle` : 'Yükle';
      gonder.dataset.kip = suren > 0 ? 'durdur' : 'yukle';
    }
    const basladi = sayim.tamam + sayim.suruyor > 0 || kuyruk.some((k) => k.gonderildi);
    if (basladi) {
      ozetP.textContent = ozet({ ...sayim, suruyor: sayim.suruyor + sayim.bekliyor * (suren > 0 && !durdu ? 1 : 0) });
      ozetP.dataset.durum = sayim.suruyor || suren ? 'suruyor' : sayim.reddedildi === 0 ? 'tamam' : sayim.tamam === 0 ? 'hata' : 'kismen';
      ozetP.hidden = false;
    }
    if (alan.dataset.durum !== 'surukleniyor') durumAyarla(suren > 0 ? 'yukleniyor' : 'bos');
  }

  function baslat() {
    while (!durdu && suren < AYNI_ANDA) {
      const oge = kuyruk.find((k) => k.durum === 'bekliyor');
      if (!oge) break;
      yukle(oge);
    }
    yenile();
    if (suren === 0) {
      const tamam = kuyruk.filter((k) => k.durum === 'tamam').length;
      const reddedildi = kuyruk.filter((k) => k.durum === 'reddedildi').length;
      kok.dispatchEvent(new CustomEvent('aktar:bitti', { bubbles: true, detail: { tamam, reddedildi } }));
    }
  }

  function yukle(oge, yeniden = false) {
    if (!yeniden) suren += 1; // kendiliğinden yeniden denemede yer zaten tutuluyor
    oge.deneme = yeniden ? oge.deneme + 1 : 0;
    oge.gonderildi = true;
    durumYaz(oge, 'yukleniyor');
    const cubuk = oge.satir.querySelector('.aktar-ilerleme');
    cubuk.value = 0;
    cubuk.setAttribute('aria-label', `${oge.dosya.name} yükleniyor`);
    notYaz(oge, 'Gönderiliyor…');

    const veri = form ? new FormData(form) : new FormData();
    veri.delete(alanAdi);
    veri.append(alanAdi, oge.dosya, oge.dosya.name);

    const xhr = new XMLHttpRequest();
    oge.xhr = xhr;
    xhr.open('POST', adres);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.upload.addEventListener('progress', (e) => {
      if (!e.lengthComputable) return;
      const yuzde = Math.min(100, Math.round((e.loaded / e.total) * 100));
      cubuk.value = yuzde;
      notYaz(oge, `Gönderiliyor… %${yuzde}`);
    });
    xhr.upload.addEventListener('load', () => {
      cubuk.removeAttribute('value'); // belirsiz: sunucu denetliyor
      notYaz(oge, 'Denetleniyor…');
    });
    const bitir = () => {
      if (oge.xhr !== xhr) return; // iptal edildi
      oge.xhr = null;
      const sonuc = yanitOku(xhr.status, xhr.responseText);
      if (sonuc.gecici && oge.deneme < OTOMATIK_DENEME) {
        const ms = bekleme(oge.deneme + 1, xhr.getResponseHeader('Retry-After'));
        cubuk.removeAttribute('value');
        notYaz(oge, `${sonuc.not} ${Math.round(ms / 1000)} sn sonra yeniden denenecek (${oge.deneme + 2}/${OTOMATIK_DENEME + 1}).`);
        oge.zaman = setTimeout(() => yukle(oge, true), ms);
        return;
      }
      durumYaz(oge, sonuc.durum, sonuc);
      notYaz(oge, sonuc.not);
      suren -= 1;
      kok.dispatchEvent(new CustomEvent('aktar:dosya', { bubbles: true, detail: { ad: oge.dosya.name, ...sonuc } }));
      baslat();
    };
    xhr.addEventListener('load', bitir);
    xhr.addEventListener('error', bitir);
    xhr.addEventListener('timeout', bitir);
    xhr.send(veri);
  }

  // ---- Seçim ----
  girdi.addEventListener('change', () => {
    ekle([...girdi.files]);
    girdi.value = '';
  });

  // ---- Sürükleme: iç öğelere girip çıkmak "ayrıldı" sayılmasın diye sayaç ----
  let derinlik = 0;
  const dosyaMi = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');
  alan.addEventListener('dragenter', (e) => {
    if (!dosyaMi(e)) return;
    e.preventDefault();
    derinlik += 1;
    durumAyarla('surukleniyor');
  });
  alan.addEventListener('dragover', (e) => {
    if (!dosyaMi(e)) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'copy';
  });
  alan.addEventListener('dragleave', () => {
    derinlik = Math.max(0, derinlik - 1);
    if (derinlik === 0) yenile();
  });
  alan.addEventListener('drop', (e) => {
    if (!dosyaMi(e)) return;
    e.preventDefault();
    derinlik = 0;
    alan.dataset.durum = 'bos';
    ekle([...e.dataTransfer.files]);
  });

  // ---- Gönderme ----
  const yukleBaslat = (e) => {
    e?.preventDefault();
    if (suren > 0) return durdur();
    durdu = false;
    if (kuyruk.some((k) => k.durum === 'bekliyor')) baslat();
  };
  if (form) form.addEventListener('submit', yukleBaslat);
  else gonder?.addEventListener('click', yukleBaslat);

  yenile();
  kok.aktar = { ekle, baslat, durdur, iptalEt, yenidenDene, kuyruk };
  return kok.aktar;
}

/** Sayfadaki bütün alanları bağlar; sonradan eklenen alan için yeniden çağrılabilir. */
export function kur(kapsam = document) {
  return [...kapsam.querySelectorAll('[data-aktar]')].map(bagla).filter(Boolean);
}

// Alan dışına bırakılan dosya tarayıcıda açılıp sayfayı terk ettirmesin.
if (typeof window !== 'undefined' && !window.__aktarKoruma) {
  window.__aktarKoruma = true;
  for (const tur of ['dragover', 'drop']) {
    window.addEventListener(tur, (e) => {
      if ([...(e.dataTransfer?.types ?? [])].includes('Files') && !e.target.closest?.('.aktar-alan')) {
        e.preventDefault();
        if (tur === 'dragover') e.dataTransfer.dropEffect = 'none';
      }
    });
  }
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => kur());
  else kur();
}
