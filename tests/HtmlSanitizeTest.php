<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Pipeline\HtmlStage;
use Aktar\Pipeline\Pipeline;
use Aktar\Reasons;
use Aktar\Sanitize\HtmlException;
use Aktar\Sanitize\HtmlSanitizer;
use Aktar\Upload\Entry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HTML temizleyici: izin listesi, adres denetimi, bilinen XSS ve mXSS vektörleri, sınırlar, hat aşaması.
 */
final class HtmlSanitizeTest extends TestCase
{
    private static function temiz(string $html, array $o = []): array
    {
        return (new HtmlSanitizer($o))->sanitize($html);
    }

    /** Gövdeyi (baş ve meta etiketleri olmadan) döner. */
    private static function govde(string $html, array $o = []): string
    {
        $out = self::temiz($html, $o)['html'];
        preg_match('#<body>(.*)</body>#s', $out, $m);

        return $m[1];
    }

    /** @return iterable<string, array{string}> */
    public static function saldirilar(): iterable
    {
        $v = [
            'script' => '<script>alert(1)</script>',
            'büyük harf' => '<ScRiPt>alert(1)</sCrIpT>',
            'img onerror' => '<img src=x onerror=alert(1)>',
            'svg onload' => '<svg onload=alert(1)>',
            'svg içinde script' => '<svg><script>alert(1)</script></svg>',
            'body onload' => '<body onload=alert(1)><p>x</p></body>',
            'javascript bağlantı' => '<a href="javascript:alert(1)">x</a>',
            'sekmeli şema' => "<a href=\"java\tscript:alert(1)\">x</a>",
            'satır sonlu şema' => "<a href=\"java\nscript:alert(1)\">x</a>",
            'baştaki boşluk' => '<a href="  javascript:alert(1)">x</a>',
            'sayısal varlık' => '<a href="&#106;avascript:alert(1)">x</a>',
            'onaltılık varlık' => '<a href="&#x6A;&#x61;vascript:alert(1)">x</a>',
            'büyük harf şema' => '<a href="JaVaScRiPt:alert(1)">x</a>',
            'vbscript' => '<a href="vbscript:msgbox(1)">x</a>',
            'data html' => '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>',
            'data svg görsel' => '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+">',
            'iframe srcdoc' => '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>',
            'object' => '<object data="javascript:alert(1)"></object>',
            'embed' => '<embed src="javascript:alert(1)">',
            'form action' => '<form action="javascript:alert(1)"><button>x</button></form>',
            'button formaction' => '<button formaction="javascript:alert(1)">x</button>',
            'meta refresh' => '<meta http-equiv="refresh" content="0;url=javascript:alert(1)">',
            'base' => '<base href="javascript:alert(1)//">',
            'link' => '<link rel="stylesheet" href="https://kotu.example/x.css">',
            'style ifadesi' => '<p style="background:url(javascript:alert(1))">x</p>',
            'style öğesi' => '<style>@import "https://kotu.example/x.css";</style>',
            'details ontoggle' => '<details open ontoggle=alert(1)><summary>x</summary></details>',
            'noscript mXSS' => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
            'math mXSS' => '<math><mtext><table><mglyph><style><!--</style><img title="--&gt;&lt;img src=1 onerror=alert(1)&gt;">',
            'svg style mXSS' => '<svg></p><style><a id="</style><img src=1 onerror=alert(1)>">',
            'template' => '<template><script>alert(1)</script></template>',
            'textarea kaçış' => '<textarea></textarea><img src=x onerror=alert(1)></textarea>',
            'title kaçış' => '<title></title><img src=x onerror=alert(1)></title>',
            'xmp' => '<xmp><img src=x onerror=alert(1)></xmp>',
            'yorum' => '<!--<img src=x onerror=alert(1)>-->',
            'koşullu yorum' => '<!--[if IE]><script>alert(1)</script><![endif]-->',
            'işleme yönergesi' => '<?php echo 1; ?><p>x</p>',
            'CDATA' => '<![CDATA[<img src=x onerror=alert(1)>]]>',
            'ad alanlı öznitelik' => '<a xlink:href="javascript:alert(1)">x</a>',
            'ad alanlı öğe' => '<svg:script>alert(1)</svg:script>',
            'tırnaksız öznitelik' => '<a href=javascript:alert(1)>x</a>',
            'çift öznitelik' => '<a href="https://ok.example" href="javascript:alert(1)">x</a>',
            'kapanmamış etiket' => '<img src=x onerror=alert(1)//',
            'iç içe a' => '<a href="https://a.example"><a href="javascript:alert(1)">x</a></a>',
            'input autofocus' => '<input autofocus onfocus=alert(1)>',
            'video' => '<video><source onerror=alert(1)></video>',
            'marquee' => '<marquee onstart=alert(1)>x</marquee>',
            'id ezme' => '<a id="location" name="cookie">x</a><img name="getElementById">',
            'protokolsüz' => '<a href="//kotu.example">x</a>',
            'ters bölü' => '<a href="\\\\kotu.example">x</a>',
            'yön değiştirici' => "<p>fatura\u{202E}gpj.exe</p>",
            'denetim karakteri' => "<p>a\x01b\x00c</p>",
        ];
        foreach ($v as $ad => $html) {
            yield $ad => [$html];
        }
    }

    #[DataProvider('saldirilar')]
    public function testAttackVectorsLeaveNothingActive(string $html): void
    {
        $out = self::temiz($html)['html'];
        $doc = new \DOMDocument();
        @$doc->loadHTML($out, LIBXML_NONET);
        $xp = new \DOMXPath($doc);
        $izinli = array_merge(array_keys(HtmlSanitizer::ELEMENTS), ['html', 'head', 'body', 'meta', 'title']);
        foreach ($xp->query('//*') as $el) {
            self::assertContains(strtolower($el->nodeName), $izinli, "izin listesinde olmayan öğe: {$el->nodeName}");
        }
        foreach ($xp->query('//body//*') as $el) {
            foreach ($el->attributes as $a) {
                $ad = strtolower($a->nodeName);
                self::assertStringStartsNotWith('on', $ad, "olay özniteliği kaldı: $ad");
                self::assertNotContains($ad, ['style', 'id', 'name', 'srcdoc', 'formaction', 'xlink:href'], "öznitelik kaldı: $ad");
                if (in_array($ad, ['href', 'src', 'cite'], true)) {
                    $u = strtolower(preg_replace('/[\x00-\x20]+/', '', $a->nodeValue));
                    self::assertMatchesRegularExpression('#^(https?:|mailto:|tel:|\#|data:image/(png|jpeg|gif|webp);base64,)#', $u, "tehlikeli adres: $u");
                }
            }
        }
        foreach (['<script', 'onerror', 'onload', 'javascript:', '<style', '<svg', '<math', '<iframe', '<!--', '<?', '‮', "\x01", "\x00"] as $yasak) {
            self::assertStringNotContainsStringIgnoringCase($yasak, preg_replace('#<head>.*</head>#s', '', $out), "çıktıda kaldı: $yasak");
        }
        // kararlılık: temiz çıktı yeniden temizlenince değişmez (ayrıştırıcı farkı yok)
        self::assertSame($out, self::temiz($out)['html'], 'ikinci temizlik çıktıyı değiştirdi');
    }

    public function testKeepsDocumentContentAndStructure(): void
    {
        $html = <<<'HTML'
            <!DOCTYPE html><html lang="tr"><head><meta charset="windows-1254"><title>  Rapor
              2026 </title><style>p{color:red}</style></head>
            <body><h1 class="b" id="x">Başlık &amp; özet</h1>
            <p>Çağrı <b>ışık</b> <em>İğde</em> &lt;kod&gt; <span lang="en" dir="ltr">word</span></p>
            <table><caption>Tablo</caption><thead><tr><th scope="col" colspan="2">A</th></tr></thead>
            <tbody><tr><td rowspan="2" colspan="abc">1</td><td>2</td></tr></tbody></table>
            <ol start="3" type="i" reversed><li value="7">madde</li></ol>
            <p><a href="https://ornek.example/a?b=1&amp;c=2" target="_blank">dış</a> <a href="#bolum">iç</a>
            <a href="mailto:a@b.example">posta</a> <a href="/yerel">göreli</a></p>
            <img src="https://iz.example/piksel.gif" alt="izleme"> <img src="data:image/png;base64,iVBORw0KGgo=" alt="gömülü" width="10" height="x">
            <font color="red">eski <center>öğe</center></font>
            </body></html>
            HTML;
        $r = self::temiz($html);
        $g = self::govde($html);
        self::assertSame('Rapor 2026', $r['title']);
        self::assertStringContainsString('<title>Rapor 2026</title>', $r['html']);
        self::assertStringContainsString('<meta charset="utf-8">', $r['html']);
        self::assertStringContainsString("Content-Security-Policy\" content=\"default-src 'none'; img-src data:", $r['html']);
        self::assertStringContainsString('<h1>Başlık &amp; özet</h1>', $g, 'id, class atıldı; varlık yeniden kaçışlandı');
        self::assertStringContainsString('<p>Çağrı <b>ışık</b> <em>İğde</em> &lt;kod&gt; <span lang="en" dir="ltr">word</span></p>', $g);
        self::assertStringContainsString('<th scope="col" colspan="2">A</th>', $g);
        self::assertStringContainsString('<td rowspan="2">1</td>', $g, 'sayı olmayan colspan atıldı');
        self::assertStringContainsString('<ol start="3" type="i" reversed=""><li value="7">madde</li></ol>', $g);
        self::assertStringContainsString('<a href="https://ornek.example/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer nofollow ugc">dış</a>', $g);
        self::assertStringContainsString('<a href="#bolum">iç</a>', $g);
        self::assertStringContainsString('<a href="mailto:a@b.example" rel="noopener noreferrer nofollow ugc">posta</a>', $g);
        self::assertStringContainsString('<a>göreli</a>', $g, 'göreli adres varsayılan olarak atılır, metin kalır');
        self::assertStringContainsString('izleme <img src="data:image/png;base64,iVBORw0KGgo=" alt="gömülü" width="10">', $g, 'dış görsel yerine alt metni');
        self::assertStringContainsString('eski öğe', $g, 'tanınmayan öğe açılır, içeriği kalır');
        self::assertStringNotContainsString('color', $g);
        self::assertSame(['öğe' => ['style' => 1, 'font' => 1, 'center' => 1], 'öznitelik' => ['class' => 1, 'id' => 1, 'colspan' => 1, 'height' => 1], 'adres' => ['göreli' => 1, 'dış görsel' => 1]], $r['removed']);
    }

    public function testOptions(): void
    {
        $html = '<p><a href="sayfa.html">g</a><img src="https://i.example/a.png" alt="a"><img src="//i.example/b.png"></p>';
        self::assertSame('<p><a href="sayfa.html" rel="noopener noreferrer nofollow ugc">g</a><img src="https://i.example/a.png" alt="a"><img src="https://i.example/b.png"></p>',
            self::govde($html, ['relative_urls' => true, 'images' => 'all']));
        self::assertSame('<p><a>g</a>a</p>', self::govde($html, ['images' => 'none']));
        self::assertStringNotContainsString('Content-Security-Policy', self::temiz('<p>x</p>', ['csp_meta' => false])['html']);
        self::assertSame('<p>x <b>y</b> z</p>', self::govde('<p>x <b>y</b> <i>z</i></p>', ['allowed_elements' => ['p', 'b']]));
        self::assertSame('<p><mark-x data-a="1">y</mark-x></p>', self::govde('<p><mark-x data-a="1" onclick="x" style="a">y</mark-x></p>', ['extra_elements' => ['mark-x' => ['data-a', 'onclick', 'style']]]));
    }

    public function testInvalidOptionsAndForbiddenElements(): void
    {
        foreach ([['bilinmeyen' => 1], ['images' => 'bazen'], ['extra_elements' => ['script' => []]], ['extra_elements' => ['iframe' => ['src']]]] as $o) {
            try {
                new HtmlSanitizer($o);
                self::fail('reddedilmeliydi: ' . json_encode($o));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEncodingAndInvalidUtf8(): void
    {
        self::assertSame('<p>Şeker ğ ü</p>', self::govde("\xEF\xBB\xBF<p>Şeker ğ ü</p>"));
        self::assertSame("<p>a\u{FFFD}b</p>", self::govde("<p>a\xFFb</p>"), 'bozuk bayt değiştirme karakteri olur');
        self::assertSame('<p>düz metin parçası</p>', self::govde('<p>düz metin parçası</p>'));
        self::assertSame('<p>Şeker ılık İğne</p>', self::govde("<meta charset=\"windows-1254\"><p>\xDEeker \xFDl\xFDk \xDD\xF0ne</p>"), 'UTF-8 olmayan belge bildirdiği kodlamadan çevrilir');
        self::assertSame('<p>Şeker</p>', self::govde('<meta charset="windows-1254"><p>Şeker</p>'), 'geçerli UTF-8 belgede yanlış bildirim yok sayılır');
        self::assertSame('<p>yalın metin</p>', self::govde('yalın metin'), 'libxml çıplak metni paragrafa alır');
        self::assertSame('', self::govde(''));
    }

    public function testLimits(): void
    {
        $derin = str_repeat('<div>', 300) . 'x' . str_repeat('</div>', 300);
        try {
            self::temiz($derin);
            self::fail('derinlik sınırı');
        } catch (HtmlException $e) {
            self::assertSame('too_deep', $e->kind);
        }
        self::assertStringContainsString('x', self::temiz($derin, ['max_depth' => 400])['html']);
        try {
            self::temiz(str_repeat('<b>x</b>', 50), ['max_nodes' => 60]);
            self::fail('öğe sınırı');
        } catch (HtmlException $e) {
            self::assertSame('too_complex', $e->kind);
        }
        try {
            self::temiz(str_repeat('x', 101), ['max_bytes' => 100]);
            self::fail('boyut sınırı');
        } catch (HtmlException $e) {
            self::assertSame('too_large', $e->kind);
        }
        $t0 = microtime(true);
        self::temiz(str_repeat('<p>Satır <b>kalın</b> <a href="https://a.example">b</a></p>', 20000));
        self::assertLessThan(5, microtime(true) - $t0, '1,2 MB belge birkaç saniyede temizlenir');
    }

    public function testDescribeAndDanger(): void
    {
        $r = self::temiz('<script>a</script><script>b</script><p onclick="x" onmouseover="y">p</p><a href="javascript:1">a</a><a href="x">b</a>')['removed'];
        self::assertSame('2 script öğesi, 2 olay özniteliği (on…), 1 javascript: adresi, 1 göreli adres', HtmlSanitizer::describe($r));
        self::assertTrue(HtmlSanitizer::dangerous($r));
        self::assertFalse(HtmlSanitizer::dangerous(self::temiz('<font>x</font><a href="y">z</a>')['removed']));
        self::assertSame('', HtmlSanitizer::describe(self::temiz('<p>temiz</p>')['removed']));
    }

    // ---------- Hat aşaması ----------

    private function dosya(string $ad, string $icerik): Entry
    {
        $yol = tempnam(sys_get_temp_dir(), 'aktar-html-');
        file_put_contents($yol, $icerik);

        return new Entry($ad, $yol, strlen($icerik), UPLOAD_ERR_OK, uploaded: false);
    }

    private function hat(HtmlStage $asama): array
    {
        $kok = sys_get_temp_dir() . '/aktar-html-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar', 'www'] as $d) {
            mkdir("$kok/$d", 0750, true);
        }
        $kok = (string) realpath($kok);
        $config = Config::fromArray([
            'quarantine_dir' => "$kok/karantina",
            'destination_dir' => "$kok/dosyalar",
            'document_root' => "$kok/www",
            'allowed_extensions' => ['html', 'htm', 'txt'],
        ]);

        return [(new Pipeline($config))->withStage($asama), $kok];
    }

    public function testStageCleansHtmlUploadAndLeavesOthers(): void
    {
        [$hat, $kok] = $this->hat(new HtmlStage());
        try {
            $r = $hat->process([$this->dosya('sayfa.html', '<!DOCTYPE html><html><body><p onclick="x">Merhaba</p><script>alert(1)</script></body></html>')]);
            self::assertSame([], array_map(fn ($x) => $x->reason . ': ' . $x->message, $r->rejected()));
            $kabul = $r->accepted()[0];
            $icerik = file_get_contents($kabul->file->path);
            self::assertStringContainsString('<p>Merhaba</p>', $icerik);
            self::assertStringNotContainsString('script', $icerik);
            self::assertSame('HTML temizlendi; atılanlar: 1 script öğesi, 1 olay özniteliği (on…).', $kabul->notes['html']);
            self::assertSame(strlen($icerik), $kabul->file->size, 'boyut yeni içerikten');

            $rp = $hat->process([$this->dosya('parca.htm', '<p>yalnız <b>parça</b></p>')]);
            self::assertNotEmpty($rp->accepted(), json_encode($rp->toArray(), JSON_UNESCAPED_UNICODE));
            $parca = $rp->accepted()[0];
            self::assertSame('HTML izin listesinden geçti; atılan bir şey yok.', $parca->notes['html'], 'libmagic düz metin dese de .htm temizlenir');

            $metin = $hat->process([$this->dosya('not.txt', "a < b ve c > d; onclick=x\n")])->accepted()[0];
            self::assertSame("a < b ve c > d; onclick=x\n", file_get_contents($metin->file->path), 'txt dosyasına dokunulmaz');
            self::assertArrayNotHasKey('html', $metin->notes);
        } finally {
            exec('rm -rf ' . escapeshellarg($kok));
        }
    }

    public function testStageRejectsDangerousWhenAsked(): void
    {
        [$hat, $kok] = $this->hat(new HtmlStage(rejectDangerous: true));
        try {
            $r = $hat->process([$this->dosya('a.html', '<p>iyi</p>'), $this->dosya('b.html', '<a href="javascript:alert(1)">kötü</a>')]);
            self::assertCount(1, $r->accepted());
            self::assertSame(RejectedException::HTML_UNSAFE, $r->rejected()[0]->reason);
            self::assertSame(422, Reasons::ALL[RejectedException::HTML_UNSAFE]['http']);

            [$hat2, $kok2] = $this->hat(new HtmlStage(['max_depth' => 10]));
            $r2 = $hat2->process([$this->dosya('derin.html', str_repeat('<div>', 20) . 'x')]);
            self::assertSame(RejectedException::HTML_UNREADABLE, $r2->rejected()[0]->reason);
            exec('rm -rf ' . escapeshellarg($kok2));
        } finally {
            exec('rm -rf ' . escapeshellarg($kok));
        }
    }
}
