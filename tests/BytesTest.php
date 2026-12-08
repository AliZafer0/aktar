<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Exception\ConfigurationException;
use Aktar\Support\Bytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BytesTest extends TestCase
{
    /** @return iterable<string, array{int|string, int}> */
    public static function sizes(): iterable
    {
        yield 'sayı' => [2048, 2048];
        yield 'metin sayı' => ['2048', 2048];
        yield 'K' => ['512K', 524288];
        yield 'KB küçük harf' => ['512kb', 524288];
        yield 'M boşluklu' => [' 10 M ', 10485760];
        yield 'ondalık' => ['1.5G', 1610612736];
        yield 'B' => ['100B', 100];
    }

    #[DataProvider('sizes')]
    public function testParse(int|string $in, int $out): void
    {
        self::assertSame($out, Bytes::parse($in));
    }

    public function testParseRejects(): void
    {
        foreach (['', '10T', 'M', '-1M', '1,5M', '10 megabayt', '99999999999G'] as $bad) {
            try {
                Bytes::parse($bad, 'deneme');
                self::fail("kabul edilmemeliydi: $bad");
            } catch (ConfigurationException $e) {
                self::assertStringStartsWith('deneme:', $e->getMessage());
            }
        }
    }

    public function testFromIniFollowsPhpRules(): void
    {
        self::assertSame(2097152, Bytes::fromIni('2M'));
        self::assertSame(2097152, Bytes::fromIni('2m'));
        self::assertSame(1073741824, Bytes::fromIni('1G'));
        self::assertSame(1000, Bytes::fromIni('1000'));
        self::assertNull(Bytes::fromIni('0'));
        self::assertNull(Bytes::fromIni('-1'));
        self::assertNull(Bytes::fromIni(''));
        self::assertNull(Bytes::fromIni(false));
    }

    public function testFormat(): void
    {
        self::assertSame('512 B', Bytes::format(512));
        self::assertSame('1,5 KB', Bytes::format(1536));
        self::assertSame('10 MB', Bytes::format(10485760));
        self::assertSame('2,5 GB', Bytes::format(2684354560));
    }
}
