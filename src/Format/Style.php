<?php

namespace MaxBeckers\YamlParser\Format;

final class Style
{
    public const AUTO = 'auto';
    public const PLAIN = 'plain';
    public const SINGLE = 'single';
    public const DOUBLE = 'double';
    public const LITERAL = 'literal';
    public const FOLDED = 'folded';
    public const BLOCK = 'block';
    public const FLOW = 'flow';

    public const SCALAR = [
        self::AUTO, self::PLAIN, self::SINGLE, self::DOUBLE, self::LITERAL, self::FOLDED,
    ];
    public const COLLECTION = [self::AUTO, self::BLOCK, self::FLOW];
    public const ALL = [
        self::AUTO, self::PLAIN, self::SINGLE, self::DOUBLE,
        self::LITERAL, self::FOLDED, self::BLOCK, self::FLOW,
    ];
    public const BLOCK_SCALAR = [self::LITERAL, self::FOLDED];
}
