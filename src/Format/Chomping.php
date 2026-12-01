<?php

namespace MaxBeckers\YamlParser\Format;

final class Chomping
{
    public const AUTO = 'auto';
    public const STRIP = 'strip';
    public const CLIP = 'clip';
    public const KEEP = 'keep';

    public const ALL = [self::AUTO, self::STRIP, self::CLIP, self::KEEP];
}
