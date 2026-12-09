<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Support\ClientName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientNameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function adlar(): iterable
    {
        yield 'düz' => ['rapor.pdf', 'rapor.pdf'];
        yield 'Türkçe' => ['Şükrü çiğdem öğün.jpg', 'Şükrü çiğdem öğün.jpg'];
        yield 'üst dizin' => ['../../etc/passwd', 'passwd'];
        yield 'Windows yolu' => ['C:\\Users\\ali\\Masaüstü\\foto.png', 'foto.png'];
        yield 'denetim karakteri' => ["a\x00b\nc.txt", 'abc.txt'];
        yield 'yön değiştirici' => ["fatura\u{202E}gpj.exe", 'faturagpj.exe'];
        yield 'baştaki ve sondaki nokta' => ['  ..gizli.  ', 'gizli'];
        yield 'boş' => ['', 'adsiz'];
        yield 'yalnız bölü' => ['/', 'adsiz'];
        yield 'geçersiz UTF-8' => ["a\xff\xfeb.txt", 'a??b.txt'];
    }

    #[DataProvider('adlar')]
    public function testTemizler(string $girdi, string $beklenen): void
    {
        self::assertSame($beklenen, ClientName::clean($girdi));
    }

    public function testUzunAdHarfOrtasindanKesilmez(): void
    {
        $ad = ClientName::clean(str_repeat('ş', 300) . '.txt');
        self::assertLessThanOrEqual(ClientName::MAX_BYTES, strlen($ad));
        self::assertTrue((bool) preg_match('//u', $ad), 'geçerli UTF-8 kalmalı');
    }
}
