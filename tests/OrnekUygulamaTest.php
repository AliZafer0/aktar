<?php

declare(strict_types=1);

namespace Aktar\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * examples/basit uçtan uca: PHP'nin yerleşik sunucusu geçici bir veri diziniyle başlatılır, gerçek çok parçalı
 * istekler yollanır. Sayfa → CSRF → yükleme (JSON ve betiksiz form) → içe aktarma → dosyayı güvenli başlıklarla
 * geri alma zinciri denenir.
 */
#[Group('e2e')]
final class OrnekUygulamaTest extends TestCase
{
    /** @var resource|null */
    private static $sunucu = null;
    private static string $adres = '';
    private static string $var = '';
    private static string $cerez = '';
    private static string $belirtec = '';

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x89\x99=\x1d\x00\x00\x00\x00IEND\xaeB`\x82";

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !ini_get('allow_url_fopen')) {
            return;
        }
        self::$var = sys_get_temp_dir() . '/aktar-ornek-' . bin2hex(random_bytes(4));
        mkdir(self::$var, 0750, true);
        $kok = dirname(__DIR__);
        $port = self::bosPort();
        self::$adres = "http://127.0.0.1:$port";
        $komut = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$kok/examples/basit/public", "$kok/examples/basit/public/index.php"];
        $ortam = ['AKTAR_ORNEK_VAR' => self::$var] + getenv();
        self::$sunucu = proc_open($komut, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $borular, $kok, $ortam);
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port, $no, $hata, 0.05)) {
                return;
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$sunucu) {
            proc_terminate(self::$sunucu);
            proc_close(self::$sunucu);
        }
        if (self::$var !== '' && is_dir(self::$var)) {
            exec('rm -rf ' . escapeshellarg(self::$var));
        }
    }

    protected function setUp(): void
    {
        if (!self::$sunucu) {
            self::markTestSkipped('proc_open ya da allow_url_fopen yok');
        }
    }

    private static function bosPort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }

    /** @return array{int, array<string, string>, string} durum, başlıklar (küçük harf), gövde */
    private static function istek(string $yontem, string $yol, ?string $govde = null, array $basliklar = []): array
    {
        $h = $basliklar;
        if (self::$cerez !== '') {
            $h[] = 'Cookie: ' . self::$cerez;
        }
        $ctx = stream_context_create(['http' => [
            'method' => $yontem,
            'header' => implode("\r\n", $h),
            'content' => $govde ?? '',
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $icerik = (string) file_get_contents(self::$adres . $yol, false, $ctx);
        $satirlar = $http_response_header ?? [];
        preg_match('#HTTP/\S+ (\d+)#', $satirlar[0] ?? '', $m);
        $bas = [];
        foreach (array_slice($satirlar, 1) as $s) {
            [$ad, $deger] = array_map('trim', explode(':', $s, 2)) + [1 => ''];
            $bas[strtolower($ad)] = $deger;
        }
        if (isset($bas['set-cookie'])) {
            self::$cerez = explode(';', $bas['set-cookie'])[0];
        }
        return [(int) ($m[1] ?? 0), $bas, $icerik];
    }

    /** @param list<array{string, string}> $dosyalar [ad, içerik] */
    private static function yukle(array $dosyalar, ?string $belirtec, bool $json = true): array
    {
        $sinir = 'aktar' . bin2hex(random_bytes(8));
        $g = '';
        if ($belirtec !== null) {
            $g .= "--$sinir\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\n$belirtec\r\n";
        }
        foreach ($dosyalar as [$ad, $icerik]) {
            $g .= "--$sinir\r\nContent-Disposition: form-data; name=\"dosyalar[]\"; filename=\"$ad\"\r\nContent-Type: application/octet-stream\r\n\r\n$icerik\r\n";
        }
        $g .= "--$sinir--\r\n";
        return self::istek('POST', '/yukle', $g, [
            "Content-Type: multipart/form-data; boundary=$sinir",
            'Accept: ' . ($json ? 'application/json' : 'text/html'),
        ]);
    }

    public function testSayfaAlaniVeBelirteciVerir(): void
    {
        [$durum, $bas, $govde] = self::istek('GET', '/');
        self::assertSame(200, $durum);
        self::assertStringContainsString('data-aktar', $govde);
        self::assertStringContainsString('name="dosyalar[]"', $govde);
        self::assertStringContainsString("frame-ancestors 'none'", $bas['content-security-policy'] ?? '');
        self::assertMatchesRegularExpression('/name="_token" value="([a-f0-9]{32})"/', $govde);
        preg_match('/name="_token" value="([a-f0-9]{32})"/', $govde, $m);
        self::$belirtec = $m[1];
        self::assertNotSame('', self::$cerez, 'oturum çerezi gelmeli');

        [$durum, $bas] = self::istek('GET', '/aktar/aktar.js');
        self::assertSame(200, $durum);
        self::assertStringStartsWith('text/javascript', $bas['content-type'] ?? '');
        self::assertSame(404, self::istek('GET', '/aktar/../composer.json')[0]);
    }

    public function testBelirtecsizYuklemeReddedilir(): void
    {
        [$durum, , $govde] = self::yukle([['nokta.png', self::PNG]], 'yanlis');
        self::assertSame(403, $durum);
        self::assertSame('rejected', json_decode($govde, true)['status']);
        self::assertSame([], glob(self::$var . '/dosyalar/*'), 'hiçbir dosya içe aktarılmamalı');
    }

    public function testYuklemeIceAktarmaVeGeriAlma(): void
    {
        self::istek('GET', '/');
        [$durum, , $govde] = self::yukle([
            ['nokta.png', self::PNG],
            ['kabuk.php.png', self::PNG],
            ['sahte.png', '<?php system($_GET[1]);'],
        ], self::$belirtec ?: $this->belirtecAl());
        $rapor = json_decode($govde, true);
        self::assertSame('partial', $rapor['status']);
        self::assertSame(200, $durum, 'bir kısmı geçtiyse 200, ayrıntı gövdede');
        $kabul = array_values(array_filter($rapor['files'], fn ($f) => $f['status'] === 'accepted'));
        self::assertCount(1, $kabul);
        self::assertSame('nokta.png', $kabul[0]['name']);
        self::assertSame('image/png', $kabul[0]['type']);
        $nedenler = array_column(array_filter($rapor['files'], fn ($f) => $f['status'] === 'rejected'), 'reason');
        sort($nedenler);
        self::assertSame(['extension_double', 'signature_executable'], $nedenler);
        self::assertArrayNotHasKey('path', $kabul[0], 'yanıtta yol olmamalı');

        // karantinada değil hedefte
        $id = $kabul[0]['id'];
        self::assertFileExists(self::$var . "/dosyalar/$id.png");
        self::assertSame([], array_filter(glob(self::$var . '/karantina/**/*') ?: [], 'is_file'), 'karantina boşalmalı');

        // liste ve dosya
        [, , $liste] = self::istek('GET', '/liste');
        self::assertSame('nokta.png', json_decode($liste, true)[0]['ad']);
        [$durum, $bas, $icerik] = self::istek('GET', "/dosya/$id");
        self::assertSame(200, $durum);
        if (extension_loaded('gd')) {
            // görsel aşaması dosyayı yeniden kodladı: aynı görsel, başka baytlar
            self::assertSame([1, 1], array_slice((array) getimagesizefromstring($icerik), 0, 2));
            self::assertStringContainsString('yeniden kodlandı', (string) ($kabul[0]['notes']['görsel'] ?? ''));
        } else {
            self::assertSame(self::PNG, $icerik);
        }
        self::assertSame('image/png', $bas['content-type']);
        self::assertSame('nosniff', $bas['x-content-type-options']);
        self::assertStringContainsString('sandbox', $bas['content-security-policy']);
        self::assertStringStartsWith('inline;', $bas['content-disposition']);

        self::assertSame(404, self::istek('GET', '/dosya/' . str_repeat('0', 32))[0]);
        self::assertSame(404, self::istek('GET', '/dosya/../ayarlar.php')[0]);

        // kayıt: bir kabul, iki ret, aynı istek kimliği
        $satirlar = array_map(fn ($s) => json_decode($s, true), file(self::$var . '/kayit.jsonl', FILE_IGNORE_NEW_LINES));
        self::assertSame(['file.accepted', 'file.rejected', 'file.rejected'], array_column($satirlar, 'event'));
        self::assertCount(1, array_unique(array_column($satirlar, 'request')));
    }

    public function testBetiksizFormHtmlRaporDoner(): void
    {
        self::istek('GET', '/');
        [$durum, $bas, $govde] = self::yukle([['notlar.txt', "satır bir\nsatır iki\n"]], self::$belirtec ?: $this->belirtecAl(), json: false);
        self::assertSame(200, $durum);
        self::assertStringStartsWith('text/html', $bas['content-type']);
        self::assertStringContainsString('notlar.txt', $govde);
        self::assertStringContainsString('aktar-ozet', $govde);
        // indirilir, sayfada açılmaz
        $id = json_decode(self::istek('GET', '/liste')[2], true)[0]['id'];
        [, $bas] = self::istek('GET', "/dosya/$id");
        self::assertStringStartsWith('attachment;', $bas['content-disposition']);
    }

    private function belirtecAl(): string
    {
        preg_match('/name="_token" value="([a-f0-9]{32})"/', self::istek('GET', '/')[2], $m);
        return self::$belirtec = $m[1];
    }
}
