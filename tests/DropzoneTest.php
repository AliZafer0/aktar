<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\ConfigurationException;
use Aktar\Pipeline\Inspection;
use Aktar\Pipeline\Report;
use Aktar\Pipeline\Result;
use Aktar\Ui\Dropzone;
use Aktar\Upload\QuarantinedFile;
use PHPUnit\Framework\TestCase;

final class DropzoneTest extends TestCase
{
    private const INI = ['upload_max_filesize' => '8M', 'post_max_size' => '20M'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktar-alan-' . bin2hex(random_bytes(4));
        foreach (['karantina', 'dosyalar'] as $dir) {
            mkdir("$this->root/$dir", 0750, true);
        }
        $this->root = (string) realpath($this->root);
    }

    protected function tearDown(): void
    {
        rmdir("$this->root/karantina");
        rmdir("$this->root/dosyalar");
        rmdir($this->root);
    }

    private function config(array $extra = []): Config
    {
        return Config::fromArray($extra + [
            'quarantine_dir' => "$this->root/karantina",
            'destination_dir' => "$this->root/dosyalar",
            'allowed_extensions' => ['jpg', 'png', 'pdf'],
            'max_file_size' => '10M',
            'max_files' => 5,
        ]);
    }

    /** @return \DOMDocument çıktı geçerli bir HTML parçası olarak ayrıştırılır */
    private function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        $errors = array_filter(libxml_get_errors(), static fn (\LibXMLError $e): bool => !str_contains($e->message, 'Tag ') || !preg_match('/(svg|path|template|progress) invalid/', $e->message));
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $this->assertSame([], array_map(static fn (\LibXMLError $e): string => trim($e->message), $errors));
        return new \DOMXPath($doc);
    }

    private function attr(\DOMXPath $x, string $query, string $name): string
    {
        $node = $x->query($query)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node, $query);
        return $node->getAttribute($name);
    }

    public function testRendersWorkingFormWithoutJavaScript(): void
    {
        $html = Dropzone::render($this->config(), ['ini' => self::INI, 'action' => '/yukle']);
        $x = $this->dom($html);

        $this->assertSame('multipart/form-data', $this->attr($x, '//form', 'enctype'));
        $this->assertSame('post', $this->attr($x, '//form', 'method'));
        $this->assertSame('/yukle', $this->attr($x, '//form', 'action'));
        $this->assertSame('dosyalar[]', $this->attr($x, '//input[@type="file"]', 'name'));
        $this->assertSame('.jpg,.pdf,.png', $this->attr($x, '//input[@type="file"]', 'accept'));
        $this->assertSame(1, $x->query('//input[@type="file"][@multiple][@required]')->length);
        $this->assertSame(1, $x->query('//button[@type="submit"]')->length);

        // Etiket girdiye bağlı, ipucu aria-describedby ile okunuyor.
        $this->assertSame('aktar-girdi', $this->attr($x, '//label', 'for'));
        $this->assertSame('aktar-ipucu', $this->attr($x, '//input[@type="file"]', 'aria-describedby'));
        $this->assertSame('JPG, PDF ve PNG · dosya başına en çok 8 MB · en çok 5 dosya · toplam 20 MB', $x->query('//p[@id="aktar-ipucu"]')->item(0)->textContent);

        // Sonuç listesi boşken gizli, betik için satır şablonu var.
        $this->assertSame(1, $x->query('//ul[@id="aktar-liste"][@hidden]')->length);
        $this->assertSame(1, $x->query('//template[@class="aktar-sablon"]')->length);
        $this->assertSame('bos', $this->attr($x, '//div[@class="aktar-alan"]', 'data-durum'));
    }

    public function testLimitsForScriptFollowServerRules(): void
    {
        $x = $this->dom(Dropzone::render($this->config(['max_total_size' => '30M']), ['ini' => self::INI]));
        $form = '//form[@data-aktar]';
        $this->assertSame((string) (8 * 1048576), $this->attr($x, $form, 'data-en-buyuk'));   // upload_max_filesize ayardan küçük
        $this->assertSame((string) (20 * 1048576), $this->attr($x, $form, 'data-toplam'));    // post_max_size toplamı sınırlar
        $this->assertSame('5', $this->attr($x, $form, 'data-adet'));
        $this->assertSame('jpg,pdf,png', $this->attr($x, $form, 'data-uzantilar'));
        $this->assertStringContainsString('toplam 20 MB', $x->query('//p[@id="aktar-ipucu"]')->item(0)->textContent);
    }

    public function testSingleFileFieldHasNoBrackets(): void
    {
        $x = $this->dom(Dropzone::render($this->config(['max_files' => 1]), ['ini' => self::INI, 'field' => 'belge']));
        $this->assertSame('belge', $this->attr($x, '//input[@type="file"]', 'name'));
        $this->assertSame(0, $x->query('//input[@multiple]')->length);
        $this->assertSame('Dosyayı buraya bırak ya da seç', $x->query('//label')->item(0)->textContent);
    }

    public function testWithoutFormWrapperAndWithCsrf(): void
    {
        $html = Dropzone::render($this->config(), [
            'ini' => self::INI,
            'form' => false,
            'id' => 'kapak',
            'csrf' => ['name' => '_token', 'value' => 'a"b<c>'],
        ]);
        $x = $this->dom($html);
        $this->assertSame(0, $x->query('//form')->length);
        $this->assertSame(1, $x->query('//div[@id="kapak"][@data-aktar]')->length);
        $this->assertSame('kapak-girdi', $this->attr($x, '//input[@type="file"]', 'id'));
        $this->assertSame('a"b<c>', $this->attr($x, '//input[@name="_token"]', 'value'));
        $this->assertStringNotContainsString('a"b<c>', $html);
    }

    public function testReportRendersResultsAndEscapesClientNames(): void
    {
        $file = new QuarantinedFile(str_repeat('a', 32), '/yok', 2048, str_repeat('0', 64), 'tatil.jpg', new \DateTimeImmutable());
        $ok = Result::accepted(new Inspection($file, 'jpg'));
        $bad = Result::rejected('<img src=x onerror=alert(1)>.exe', 'extension_not_allowed', '“.exe” uzantılı dosyalar alınmıyor.', 'ad');
        $html = Dropzone::render($this->config(), ['ini' => self::INI, 'report' => new Report([$ok, $bad])]);
        $x = $this->dom($html);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertSame(0, $x->query('//ul[@id="aktar-liste"][@hidden]')->length);
        $rows = $x->query('//ul[@id="aktar-liste"]/li');
        $this->assertSame(2, $rows->length);
        $this->assertSame('tamam', $rows->item(0)->getAttribute('data-durum'));
        $this->assertSame('2 KB', $x->query('.//span[@class="aktar-boyut"]', $rows->item(0))->item(0)->textContent);
        $this->assertSame('reddedildi', $rows->item(1)->getAttribute('data-durum'));
        $this->assertSame('<img src=x onerror=alert(1)>.exe', $x->query('.//span[@class="aktar-ad"]', $rows->item(1))->item(0)->textContent);
        $this->assertSame('“.exe” uzantılı dosyalar alınmıyor.', $x->query('.//span[@class="aktar-not"]', $rows->item(1))->item(0)->textContent);

        $summary = $x->query('//p[@class="aktar-ozet"]')->item(0);
        $this->assertSame('kismen', $summary->getAttribute('data-durum'));
        $this->assertSame('alert', $summary->getAttribute('role'));
        $this->assertSame('2 dosyadan 1 tanesi yüklendi; ötekilerin nedeni aşağıda.', $summary->textContent);
        $this->assertSame('kismen', $this->attr($x, '//div[@class="aktar-alan"]', 'data-durum'));
    }

    public function testBatchRejectionShowsItsMessage(): void
    {
        $report = new Report([], 'too_many_files', 'En çok 5 dosya yükleyebilirsin.');
        $x = $this->dom(Dropzone::render($this->config(), ['ini' => self::INI, 'report' => $report]));
        $this->assertSame('En çok 5 dosya yükleyebilirsin.', $x->query('//p[@class="aktar-ozet"]')->item(0)->textContent);
        $this->assertSame('hata', $this->attr($x, '//div[@class="aktar-alan"]', 'data-durum'));
        $this->assertSame(1, $x->query('//ul[@id="aktar-liste"][@hidden]')->length);
    }

    public function testTypeList(): void
    {
        $this->assertSame('', Dropzone::typeList([]));
        $this->assertSame('PDF', Dropzone::typeList(['pdf']));
        $this->assertSame('JPG ve JPEG', Dropzone::typeList(['jpg', 'jpeg']));
        $this->assertSame('TXT, Markdown ve CSV', Dropzone::typeList(['txt', 'md', 'csv']));
    }

    public function testRejectsBadOptions(): void
    {
        foreach ([['idd' => 'x'], ['id' => '1x'], ['id' => 'a b'], ['field' => 'a[]'], ['field' => 'x"y']] as $bad) {
            try {
                Dropzone::render($this->config(), $bad + ['ini' => self::INI]);
                $this->fail('Kabul edilmemeliydi: ' . json_encode($bad));
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStylesheetCoversEveryStateTheMarkupUses(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../frontend/aktar.css');
        foreach (['surukleniyor', 'yukleniyor', 'tamam', 'kismen', 'hata', 'bekliyor', 'reddedildi', 'iptal'] as $state) {
            $this->assertStringContainsString('data-durum="' . $state . '"', $css, $state);
        }
        foreach (['aktar-alan', 'aktar-girdi', 'aktar-baslik', 'aktar-ipucu', 'aktar-secildi', 'aktar-birak', 'aktar-liste', 'aktar-satir', 'aktar-ad', 'aktar-boyut', 'aktar-not', 'aktar-ilerleme', 'aktar-kaldir', 'aktar-yeniden', 'aktar-ozet', 'aktar-gonder'] as $class) {
            $this->assertStringContainsString('.' . $class, $css, $class);
        }
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('forced-colors', $css);
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'));
    }
}
