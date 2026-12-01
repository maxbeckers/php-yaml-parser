<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Tests\Support\ValueGraphComparison;
use PHPUnit\Framework\TestCase;

final class ValueGraphComparisonTest extends TestCase
{
    public function testComparesCyclesAndPreservesIdentityBothWays(): void
    {
        $left = new \ArrayObject();
        $left['self'] = $left;
        $right = new \ArrayObject();
        $right['self'] = $right;
        self::assertNull((new ValueGraphComparison())->difference([$left, $left], [$right, $right]));

        $other = new \ArrayObject();
        $other['self'] = $other;
        self::assertStringContainsString(
            'shared identity was lost',
            (new ValueGraphComparison())->difference([$left, $left], [$right, $other]),
        );
        self::assertStringContainsString(
            'distinct collections were merged',
            (new ValueGraphComparison())->difference([$left, $other], [$right, $right]),
        );
    }

    public function testComparesTypesKeysNanAndSignedZero(): void
    {
        self::assertNull((new ValueGraphComparison())->difference([NAN, INF, -0.0], [NAN, INF, -0.0]));
        self::assertStringContainsString('zero sign differs', (new ValueGraphComparison())->difference(-0.0, 0.0));
        self::assertStringContainsString('values or scalar types differ', (new ValueGraphComparison())->difference(1, 1.0));
        self::assertStringContainsString('collection type or keys differ', (new ValueGraphComparison())->difference(['key' => 1], [1]));
        self::assertStringContainsString('expected ArrayObject', (new ValueGraphComparison())->difference(new \ArrayObject(), []));
    }
}
