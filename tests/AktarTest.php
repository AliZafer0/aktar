<?php

declare(strict_types=1);

namespace Aktar\Tests;

use Aktar\Aktar;
use Aktar\Exception\AktarException;
use Aktar\Exception\ConfigurationException;
use PHPUnit\Framework\TestCase;

final class AktarTest extends TestCase
{
    public function testSurumAnlamsalSurumlemeyeUyar(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', Aktar::VERSION);
    }

    public function testAyarHatasiOrtakArayuzleYakalanir(): void
    {
        $e = new ConfigurationException('karantina dizini yok');

        self::assertInstanceOf(AktarException::class, $e);
        self::assertInstanceOf(\InvalidArgumentException::class, $e);
    }
}
