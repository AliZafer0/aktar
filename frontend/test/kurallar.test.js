import test from 'node:test';
import assert from 'node:assert/strict';
import { bekleme, boyutYaz, denetle, ozet, sinirlar, turListesi, uzanti, yanitOku } from '../kurallar.js';

test('boyutYaz PHP Bytes::format ile aynı', () => {
  assert.equal(boyutYaz(0), '0 B');
  assert.equal(boyutYaz(1023), '1023 B');
  assert.equal(boyutYaz(2048), '2 KB');
  assert.equal(boyutYaz(284000), '277 KB');
  assert.equal(boyutYaz(1.8 * 1048576), '1,8 MB');
  assert.equal(boyutYaz(8 * 1048576), '8 MB');
  assert.equal(boyutYaz(3 * 1073741824), '3 GB');
});

test('uzanti: son nokta, küçük harf, sondaki nokta ve boşluk sayılmaz', () => {
  assert.equal(uzanti('Tatil.JPG'), 'jpg');
  assert.equal(uzanti('kabuk.php.jpg'), 'jpg');
  assert.equal(uzanti('kabuk.php. '), 'php');
  assert.equal(uzanti('.htaccess'), '');
  assert.equal(uzanti('BENIOKU'), '');
  assert.equal(uzanti('FOTO.İNDİR.PNG'), 'png');
});

test('sinirlar: data-* okunur, bozuk değer sınırsız sayılır', () => {
  const s = sinirlar({ enBuyuk: '1024', toplam: 'x', adet: '3', uzantilar: 'jpg, PNG,,pdf' });
  assert.deepEqual(s, { enBuyuk: 1024, toplam: Infinity, adet: 3, uzantilar: ['jpg', 'png', 'pdf'] });
  assert.equal(sinirlar({}).adet, Infinity);
});

test('turListesi PHP ile aynı', () => {
  assert.equal(turListesi([]), '');
  assert.equal(turListesi(['pdf']), 'PDF');
  assert.equal(turListesi(['jpg', 'pdf', 'png']), 'JPG, PDF ve PNG');
  assert.equal(turListesi(['txt', 'md']), 'TXT ve Markdown');
});

test('denetle: sırayla; reddedilen sayıya ve toplama katılmaz', () => {
  const s = sinirlar({ enBuyuk: '1000', toplam: '2500', adet: '3', uzantilar: 'jpg,png' });
  const d = (name, size) => ({ name, size });
  const sonuc = denetle(
    [d('a.jpg', 900), d('b.exe', 10), d('c.png', 0), d('d.png', 2000), d('e', 5), d('f.png', 900), d('g.jpg', 800), d('h.jpg', 10)],
    { adet: 0, toplam: 0 },
    s,
  );
  assert.deepEqual(
    sonuc.map((x) => x.neden),
    [null, 'extension_not_allowed', 'empty', 'too_large', 'extension_missing', null, 'total_too_large', null],
  );
  assert.match(sonuc[1].hata, /“\.exe” uzantılı dosyalar alınmıyor\. Alınan türler: JPG ve PNG\./);
  assert.equal(sonuc[3].hata, 'Dosya 2 KB; en çok 1000 B olabilir.');
  // a + f + h = 3 dosya; dördüncü geçerli dosya sayıya takılır
  assert.equal(denetle([d('i.jpg', 1)], { adet: 3, toplam: 1810 }, s)[0].neden, 'too_many');
});

test('yanitOku: Report::toArray biçimi ve bozuk yanıtlar', () => {
  assert.deepEqual(yanitOku(200, '{"status":"accepted","files":[{"name":"a.jpg","status":"accepted","id":"ab12"}]}'), {
    durum: 'tamam',
    not: 'Yüklendi',
    kimlik: 'ab12',
    gecici: false,
    tekrar: false,
  });
  assert.deepEqual(yanitOku(415, { files: [{ status: 'rejected', reason: 'signature_mismatch', message: 'İçerik uyuşmuyor.' }] }), {
    durum: 'reddedildi',
    not: 'İçerik uyuşmuyor.',
    gecici: false,
    tekrar: false,
  });
  assert.equal(yanitOku(413, '{"status":"rejected","files":[],"reason":"total_too_large","message":"Toplam büyük."}').not, 'Toplam büyük.');
  assert.equal(yanitOku(413, '<html>413 Request Entity Too Large</html>').not, 'Dosya sunucunun kabul ettiğinden büyük.');
  assert.equal(yanitOku(0, '').not, 'Bağlantı koptu.');
  assert.equal(yanitOku(502, '<h1>Bad gateway</h1>').not, 'Sunucu yanıt vermedi (502).');
});

test('ozet', () => {
  assert.equal(ozet({ toplam: 0, tamam: 0, reddedildi: 0, suruyor: 0 }), '');
  assert.equal(ozet({ toplam: 3, tamam: 1, reddedildi: 0, suruyor: 2 }), '3 dosyadan 1 tanesi yüklendi, 2 tanesi sürüyor.');
  assert.equal(ozet({ toplam: 3, tamam: 0, reddedildi: 1, suruyor: 2 }), '2 dosya yükleniyor.');
  assert.equal(ozet({ toplam: 1, tamam: 1, reddedildi: 0, suruyor: 0 }), 'Dosya yüklendi.');
  assert.equal(ozet({ toplam: 4, tamam: 4, reddedildi: 0, suruyor: 0 }), '4 dosyanın hepsi yüklendi.');
  assert.equal(ozet({ toplam: 2, tamam: 0, reddedildi: 2, suruyor: 0 }), 'Dosyaların hiçbiri yüklenemedi.');
  assert.equal(ozet({ toplam: 6, tamam: 6 - 1, reddedildi: 1, suruyor: 0 }), '6 dosyadan 5 tanesi yüklendi; ötekilerin nedeni aşağıda.');
});

test('yanitOku: hangi hata yeniden denenir', () => {
  const g = (st, b) => { const r = yanitOku(st, b); return [r.gecici, r.tekrar]; };
  assert.deepEqual(g(0, ''), [true, true], 'bağlantı koptu');
  assert.deepEqual(g(503, '<h1>bakım</h1>'), [true, true]);
  assert.deepEqual(g(429, '{"message":"Yavaş"}'), [true, true]);
  assert.deepEqual(g(500, '{"files":[{"status":"rejected","reason":"server_error","message":"Sunucu hatası"}]}'), [false, true], 'sunucu hatası: el ile');
  assert.deepEqual(g(422, '{"files":[{"status":"rejected","reason":"signature_executable","message":"Kod var"}]}'), [false, false], 'içerik reddi: hayır');
  assert.deepEqual(g(413, ''), [false, false]);
  assert.deepEqual(g(404, ''), [false, true], 'beklenmedik durum: el ile');
});

test('bekleme: Retry-After ya da 1, 3, 9 sn; en çok 30 sn', () => {
  assert.deepEqual([1, 2, 3, 5].map((d) => bekleme(d)), [1000, 3000, 9000, 30000]);
  assert.equal(bekleme(1, '4'), 4000);
  assert.equal(bekleme(1, '120'), 30000);
  assert.equal(bekleme(2, 'x'), 3000, 'tarih biçimli Retry-After yok sayılır');
});
