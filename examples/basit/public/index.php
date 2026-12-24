<?php

declare(strict_types=1);

// Aktar örnek uygulaması: tek dosyalık ön denetleyici.
//
//   GET  /             sürükle-bırak alanı ve yüklenen dosyalar
//   POST /yukle        yükleme: betikten (Accept: application/json) JSON, betiksiz formdan HTML döner
//   GET  /liste        yüklenen dosyalar (JSON)
//   GET  /dosya/{id}   dosyayı web kökünün dışından, güvenli başlıklarla verir
//   GET  /aktar/...    frontend/ altındaki betik ve stil
//
// Çalıştır (depo kökünde): php -S 127.0.0.1:8000 -t examples/basit/public examples/basit/public/index.php

use Aktar\Inspect\Extension;
use Aktar\Log\JsonLinesLogger;
use Aktar\Pipeline\ImageStage;
use Aktar\Pipeline\Pipeline;
use Aktar\Pipeline\Report;
use Aktar\Pipeline\Result;
use Aktar\Ui\Dropzone;
use Aktar\Upload\Quarantine;

$kok = dirname(__DIR__, 3);
require $kok . '/vendor/autoload.php';
[$config, $var] = require dirname(__DIR__) . '/ayarlar.php';

$yol = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$yontem = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Her yanıtta: içerik türü tahmini yok, çerçeveye alınmaz, yalnız kendi kaynaklarımız.
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// ---------- frontend/ dosyaları (yalnız bu üçü) ----------
const VARLIKLAR = [
    'aktar.js' => 'text/javascript; charset=utf-8',
    'kurallar.js' => 'text/javascript; charset=utf-8',
    'aktar.css' => 'text/css; charset=utf-8',
];
if ($yontem === 'GET' && preg_match('#^/aktar/([a-z]+\.(?:js|css))$#D', $yol, $m) && isset(VARLIKLAR[$m[1]])) {
    header('Content-Type: ' . VARLIKLAR[$m[1]]);
    header('Cache-Control: no-cache');
    readfile($kok . '/frontend/' . $m[1]);
    return;
}
if ($yontem === 'GET' && in_array($yol, ['/ornek.css', '/ornek.js'], true)) {
    header('Content-Type: ' . (str_ends_with($yol, '.css') ? 'text/css' : 'text/javascript') . '; charset=utf-8');
    readfile(dirname(__DIR__) . $yol);
    return;
}

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

// ---------- Yükleme ----------
if ($yol === '/yukle' && $yontem === 'POST') {
    // CSRF: Dropzone formdaki gizli alanı ekler; betik her istekte formun bütün alanlarını yollar.
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['_token'] ?? ''))) {
        http_response_code(403);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'rejected', 'message' => 'Oturum süresi doldu; sayfayı yenileyip yeniden dene.'], JSON_UNESCAPED_UNICODE);
        } else {
            sayfa($config, $var, null, 'Oturum süresi doldu; sayfayı yenileyip yeniden dene.');
        }
        return;
    }

    $kayit = new JsonLinesLogger($var . '/kayit.jsonl', maxBytes: 2 * 1024 * 1024, keep: 2, config: $config);
    $hat = (new Pipeline($config))->withLogger($kayit);
    if (extension_loaded('gd')) {
        // görseller yeniden kodlanır: konum ve öteki meta veri atılır, yön piksellere uygulanır, dev boyutlu görsel açılmaz
        $hat = $hat->withStage(new ImageStage());
    }
    $rapor = $hat->handleRequest('dosyalar', $_FILES, $_SERVER, $_POST);

    // İçe aktarma: kabul edilen dosya karantinadan hedef dizine taşınır, listeye yazılır.
    // (Kitaplığın kendi içe aktarma adımı gelene dek uygulama bunu kendisi yapar.)
    foreach ($rapor->accepted() as $sonuc) {
        iceAktar($config, $var, $sonuc);
    }

    http_response_code($rapor->httpStatus());
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($rapor->toArray(), JSON_UNESCAPED_UNICODE);
    } else {
        sayfa($config, $var, $rapor);
    }
    return;
}

// ---------- Liste ----------
if ($yol === '/liste' && $yontem === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array_values(array_map(fn (array $d): array => [
        'id' => $d['id'], 'ad' => $d['ad'], 'tur' => $d['tur'], 'boyut' => $d['boyut'], 'zaman' => $d['zaman'],
        'adres' => '/dosya/' . $d['id'], 'gorsel' => str_starts_with($d['tur'], 'image/'),
    ], liste($var))), JSON_UNESCAPED_UNICODE); // dizi: kimlik anahtarları JSON nesnesi yapardı
    return;
}

// ---------- Dosya ----------
if ($yontem === 'GET' && preg_match('#^/dosya/([a-f0-9]{32})$#D', $yol, $m)) {
    $d = liste($var)[$m[1]] ?? null;
    $yer = $d ? $config->destinationDir . '/' . $d['id'] . '.' . $d['uzanti'] : null;
    if (!$d || !is_file($yer) || is_link($yer)) {
        http_response_code(404);
        echo 'Dosya yok.';
        return;
    }
    // Yalnız görseller sayfada açılır; öteki her şey indirilir. CSP sandbox: dosya tarayıcıda açılsa bile
    // betik çalıştıramaz, bu sitenin çerezlerine erişemez.
    $satirIci = in_array($d['tur'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    header('Content-Type: ' . $d['tur']);
    header('Content-Length: ' . filesize($yer));
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: private, max-age=3600');
    header(sprintf(
        "Content-Disposition: %s; filename=\"%s\"; filename*=UTF-8''%s",
        $satirIci ? 'inline' : 'attachment',
        preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $d['ad']),
        rawurlencode($d['ad'])
    ));
    readfile($yer);
    return;
}

if ($yol === '/' && $yontem === 'GET') {
    sayfa($config, $var, null);
    return;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Bulunamadı.';

// ====================================================================================================

/** Kabul edilen dosyayı hedef dizine taşır ve listeye ekler. */
function iceAktar(Aktar\Config $config, string $var, Result $sonuc): void
{
    $dosya = $sonuc->file;
    if ($dosya === null || !Quarantine::validId($dosya->id)) {
        return;
    }
    $uzanti = Extension::check($config, $sonuc->clientName); // denetimden geçmiş adın uzantısı
    $hedef = $config->destinationDir . '/' . $dosya->id . '.' . $uzanti;
    if (!rename($dosya->path, $hedef)) {
        error_log('aktar örnek: taşınamadı ' . $dosya->id);
        return;
    }
    chmod($hedef, 0640);
    listeyeEkle($var, [
        'id' => $dosya->id,
        'ad' => $sonuc->clientName,
        'tur' => (string) $sonuc->type,
        'uzanti' => $uzanti,
        'boyut' => $dosya->size,
        'sha256' => $dosya->sha256,
        'zaman' => date(DATE_ATOM),
    ]);
}

/** @return array<string, array<string, mixed>> kimliğe göre, yeniden eskiye */
function liste(string $var): array
{
    $f = $var . '/liste.json';
    $veri = is_file($f) ? json_decode((string) file_get_contents($f), true) : [];
    return is_array($veri) ? $veri : [];
}

function listeyeEkle(string $var, array $kayit): void
{
    // eş zamanlı yüklemeler (betik aynı anda iki dosya yollar) kilitle sıraya girer
    $h = fopen($var . '/liste.json', 'c+');
    flock($h, LOCK_EX);
    $veri = json_decode((string) stream_get_contents($h), true);
    $veri = is_array($veri) ? $veri : [];
    $veri = [$kayit['id'] => $kayit] + $veri;
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sayfa(Aktar\Config $config, string $var, ?Report $rapor, ?string $hata = null): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; img-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    $alan = Dropzone::render($config, [
        'action' => '/yukle',
        'field' => 'dosyalar', // çok dosyada Dropzone adı dosyalar[] yapar
        'csrf' => ['name' => '_token', 'value' => $_SESSION['csrf']],
        'report' => $rapor,
    ]);
    $dosyalar = '';
    foreach (liste($var) as $d) {
        $dosyalar .= sprintf(
            '<li>%s<a href="/dosya/%s">%s</a><small>%s · %s</small></li>',
            str_starts_with($d['tur'], 'image/') ? sprintf('<img src="/dosya/%s" alt="" loading="lazy">', e($d['id'])) : '<span class="simge" aria-hidden="true">' . e(strtoupper($d['uzanti'])) . '</span>',
            e($d['id']),
            e($d['ad']),
            e(Aktar\Support\Bytes::format((int) $d['boyut'])),
            e(date('d.m.Y H:i', strtotime($d['zaman']))),
        );
    }
    $dosyalar = $dosyalar ?: '<li class="bos">Henüz dosya yok.</li>';
    $hataP = $hata ? '<p class="hata" role="alert">' . e($hata) . '</p>' : '';
    echo <<<HTML
    <!doctype html>
    <html lang="tr">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Aktar örneği</title>
      <link rel="stylesheet" href="/aktar/aktar.css">
      <link rel="stylesheet" href="/ornek.css">
      <script type="module" src="/aktar/aktar.js"></script>
      <script type="module" src="/ornek.js"></script>
    </head>
    <body>
      <main>
        <h1>Dosya yükle</h1>
        <p class="aciklama">Görsel, PDF ya da metin dosyası. Dosyalar karantinada denetlenir, geçenler aşağıda listelenir.</p>
        {$hataP}
        {$alan}
        <h2>Yüklenenler</h2>
        <ul class="dosyalar" id="dosyalar">{$dosyalar}</ul>
      </main>
    </body>
    </html>
    HTML;
}
