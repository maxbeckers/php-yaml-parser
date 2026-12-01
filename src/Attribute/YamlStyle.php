<?php

namespace MaxBeckers\YamlParser\Attribute;

use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
final readonly class YamlStyle
{
    public function __construct(public string $style, public string $chomping = Chomping::AUTO)
    {
        if (!in_array($this->style, Style::ALL, true)) {
            throw new \InvalidArgumentException('Unsupported YAML style.');
        }
        if (!in_array($this->chomping, Chomping::ALL, true)) {
            throw new \InvalidArgumentException('YAML chomping must be auto, strip, clip, or keep.');
        }
        if (!in_array($this->style, Style::BLOCK_SCALAR, true) && $this->chomping !== Chomping::AUTO) {
            throw new \InvalidArgumentException('Chomping can only be set for literal or folded scalar styles.');
        }
    }
}
