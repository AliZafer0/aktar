// Yükleme bitince "Yüklenenler" listesini sayfayı yenilemeden tazeler.
const liste = document.querySelector('#dosyalar');
const boyut = (b) => (b < 1024 ? `${b} B` : b < 1048576 ? `${(b / 1024).toFixed(1).replace('.', ',')} KB` : `${(b / 1048576).toFixed(1).replace('.', ',')} MB`);

async function tazele() {
  const res = await fetch('/liste', { headers: { Accept: 'application/json' } });
  if (!res.ok) return;
  const dosyalar = await res.json();
  liste.replaceChildren(
    ...(dosyalar.length
      ? dosyalar.map((d) => {
          const li = document.createElement('li');
          if (d.gorsel) {
            const img = document.createElement('img');
            img.src = d.adres;
            img.alt = '';
            img.loading = 'lazy';
            li.append(img);
          } else {
            const s = document.createElement('span');
            s.className = 'simge';
            s.setAttribute('aria-hidden', 'true');
            s.textContent = d.ad.split('.').pop().toUpperCase().slice(0, 4);
            li.append(s);
          }
          const a = document.createElement('a');
          a.href = d.adres;
          a.textContent = d.ad; // ad istemciden geldi: textContent ile, asla innerHTML ile değil
          const k = document.createElement('small');
          k.textContent = `${boyut(d.boyut)} · ${new Date(d.zaman).toLocaleString('tr-TR', { dateStyle: 'short', timeStyle: 'short' })}`;
          li.append(a, k);
          return li;
        })
      : [Object.assign(document.createElement('li'), { className: 'bos', textContent: 'Henüz dosya yok.' })]),
  );
}

document.addEventListener('aktar:bitti', (e) => {
  if (e.detail.tamam > 0) tazele();
});
