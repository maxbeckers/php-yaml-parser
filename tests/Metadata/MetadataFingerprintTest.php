<?php

namespace MaxBeckers\YamlParser\Tests\Metadata;

use MaxBeckers\YamlParser\Metadata\MetadataProvider;
use PHPUnit\Framework\TestCase;

final class MetadataFingerprintTest extends TestCase
{
    public function testFingerprintIsDeterministicAndDistinguishesValueShapeAndType(): void
    {
        $value = ['bytes' => "\0\xff", 'values' => [1, '1', false, null, -0.0]];
        $fingerprint = MetadataProvider::fingerprint($value);

        self::assertNotNull($fingerprint);
        self::assertSame(64, strlen($fingerprint));
        self::assertSame($fingerprint, MetadataProvider::fingerprint($value));
        self::assertNotSame($fingerprint, MetadataProvider::fingerprint(['bytes' => "\0\xff", 'values' => ['1', 1, false, null, -0.0]]));
        self::assertNotSame($fingerprint, MetadataProvider::fingerprint(['values' => [1, '1', false, null, -0.0], 'bytes' => "\0\xff"]));
        self::assertNotSame(MetadataProvider::fingerprint(-0.0), MetadataProvider::fingerprint(0.0));
    }

    public function testFingerprintDetectsObjectIdentitySharingCyclesAndMutations(): void
    {
        $shared = new \ArrayObject(['value' => 1]);
        $shared['self'] = $shared;
        $value = [$shared, $shared];
        $fingerprint = MetadataProvider::fingerprint($value);
        self::assertSame($fingerprint, MetadataProvider::fingerprint($value));

        $distinct = new \ArrayObject(['value' => 1]);
        $distinct['self'] = $distinct;
        self::assertNotSame($fingerprint, MetadataProvider::fingerprint([$shared, $distinct]));
        $shared['value'] = 2;
        self::assertNotSame($fingerprint, MetadataProvider::fingerprint($value));
    }

    public function testFloatFingerprintIsExactAndIndependentOfSerializePrecision(): void
    {
        $precision = ini_get('serialize_precision');
        self::assertIsString($precision);
        $value = 1.2345678901234567;
        $different = 1.234567890123456;
        try {
            self::assertNotFalse(ini_set('serialize_precision', '3'));
            $fingerprint = MetadataProvider::fingerprint($value);
            self::assertNotSame($fingerprint, MetadataProvider::fingerprint($different));
            self::assertNotSame(MetadataProvider::fingerprint(-0.0), MetadataProvider::fingerprint(0.0));

            self::assertNotFalse(ini_set('serialize_precision', '17'));
            self::assertSame($fingerprint, MetadataProvider::fingerprint($value));
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testFingerprintRejectsUnsupportedAndTooDeepValues(): void
    {
        self::assertNull(MetadataProvider::fingerprint(new \DateTimeImmutable()));
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertNull(MetadataProvider::fingerprint($recursive));
    }
}
