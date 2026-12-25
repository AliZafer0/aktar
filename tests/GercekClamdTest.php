<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Config;
use Aktar\Exception\RejectedException;
use Aktar\Pipeline\Pipeline;
use Aktar\Pipeline\VirusStage;
use Aktar\Scan\ClamdClient;
use Aktar\Upload\Entry;
use PHPUnit\Framework\TestCase;

/**
 * Gerçek clamd ile EICAR testi. Yalnız AKTAR_CLAMD verilince çalışır:
 *
 *     AKTAR_CLAMD=unix:///var/run/clamav/clamd.ctl vendor/bin/phpunit tests/GercekClamdTest.php
 *
 * EICAR zararsız bir test dizesidir; bütün virüs tarayıcıları onu "bulur". clamd'ye yalnız akış (INSTREAM)
 * gönderilir, diske EICAR yazılmaz (yalnız hat testinde karantinaya, test bitince silinir). clamd'nin
 * ayarına dokunulmaz; günlüğüne bir FOUND satırı düşer.
 */
final class GercekClamdTest extends TestCase
{
    private ClamdClient $clamd;

    protected function setUp(): void
    {
        $adres = getenv('AKTAR_CLAMD');
        if (!$adres) {
            self::markTestSkipped('AKTAR_CLAMD verilmedi (örnek: unix:///var/run/clamav/clamd.ctl)');
        }
        $this->clamd = new ClamdClient($adres, 30, 1024);
        if (!$this->clamd->ping()) {
            self::markTestSkipped("clamd yanıt vermiyor: $adres");
        }
    }

    public function testVersionAndCleanStream(): void
    {
        self::assertStringStartsWith('ClamAV ', $this->clamd->version());
        $r = $this->clamd->scanString("Merhaba dünya, bu temiz bir metin.\n");
        self::assertFalse($r->infected);
        $r = $this->clamd->scanString('');
        self::assertFalse($r->infected);
    }

    public function testEicarIsFoundAtTheStartOnly(): void
    {
        $r = $this->clamd->scanString(ClamdClientTest::eicar());
        self::assertTrue($r->infected);
        self::assertMatchesRegularExpression('/eicar/i', (string) $r->signature);
        self::assertTrue($this->clamd->scanString(ClamdClientTest::eicar() . str_repeat(' ', 40))->infected, 'sondaki boşluğa izin var');

        // EICAR tanımı gereği dizenin dosyanın başında olması gerekir; ortadaki EICAR imza sayılmaz.
        // (Parçalara bölünmüş akışta içeriğin bozulmadığını sahte clamd testi denetler.)
        self::assertFalse($this->clamd->scanString(str_repeat("\n", 1000) . ClamdClientTest::eicar())->infected);
    }

    public function testEicarInsideZipIsFound(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('zip eklentisi yok');
        }
        $yol = tempnam(sys_get_temp_dir(), 'aktar-zip');
        $z = new \ZipArchive();
        $z->open($yol, \ZipArchive::OVERWRITE);
        $z->addFromString('belgeler/test.txt', ClamdClientTest::eicar());
        $z->close();
        try {
            $r = $this->clamd->scanFile($yol);
        } finally {
            unlink($yol);
        }
        self::assertTrue($r->infected, 'arşivin içindeki dosya da taranır');
    }

    public function testPipelineRejectsEicarWithDetectedScanner(): void
    {
        $kok = sys_get_temp_dir() . '/aktar-gercek-' . bin2hex(random_bytes(4));
        mkdir("$kok/k", 0700, true);
        mkdir("$kok/h", 0700, true);
        $giris = "$kok/giris.txt";
        file_put_contents($giris, ClamdClientTest::eicar());
        $temiz = "$kok/temiz.txt";
        file_put_contents($temiz, "Temiz bir not.\n");
        try {
            $asama = VirusStage::detect(VirusStage::REJECT, 30, [(string) getenv('AKTAR_CLAMD')]);
            $hat = (new Pipeline(Config::fromArray(['quarantine_dir' => "$kok/k", 'destination_dir' => "$kok/h", 'allowed_extensions' => ['txt']])))->withStage($asama);
            [$kirli, $iyi] = $hat->process([
                new Entry('eicar.txt', $giris, filesize($giris), UPLOAD_ERR_OK, uploaded: false),
                new Entry('not.txt', $temiz, filesize($temiz), UPLOAD_ERR_OK, uploaded: false),
            ])->results;
            self::assertSame(RejectedException::MALWARE, $kirli->reason);
            self::assertMatchesRegularExpression('/eicar/i', (string) $kirli->message);
            self::assertTrue($iyi->isAccepted());
            self::assertSame('ClamAV ile tarandı, temiz.', $iyi->notes['virüs']);
        } finally {
            exec('rm -rf ' . escapeshellarg($kok));
        }
    }
}
