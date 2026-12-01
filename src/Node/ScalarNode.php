<?php

namespace MaxBeckers\YamlParser\Node;

use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;

final readonly class ScalarNode implements YamlNode
{
    public function __construct(
        public null|bool|int|float|string $value,
        private ?string $nodeTag = null,
        private ?string $nodeAnchor = null,
        public string $style = Style::AUTO,
        public ?string $sourceValue = null,
        public string $chomping = Chomping::AUTO,
    ) {
        NodeProperties::validate($this->nodeTag, $this->nodeAnchor);
        if (!in_array($this->style, Style::SCALAR, true)) {
            throw new \InvalidArgumentException('Unsupported scalar style.');
        }
        if (!in_array($this->chomping, Chomping::ALL, true)) {
            throw new \InvalidArgumentException('Scalar chomping must be auto, strip, clip, or keep.');
        }
        if (!in_array($this->style, Style::BLOCK_SCALAR, true) && $this->chomping !== Chomping::AUTO) {
            throw new \InvalidArgumentException('Chomping can only be set for literal or folded scalar styles.');
        }
    }

    public function tag(): ?string
    {
        return $this->nodeTag;
    }

    public function anchor(): ?string
    {
        return $this->nodeAnchor;
    }
}
