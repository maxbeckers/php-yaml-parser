<?php

namespace MaxBeckers\YamlParser\Node;

use MaxBeckers\YamlParser\Format\Style;

final readonly class SequenceNode implements YamlNode
{
    /**
     * @param list<YamlNode> $items
     */
    public function __construct(
        public array $items,
        private ?string $nodeTag = null,
        private ?string $nodeAnchor = null,
        public string $style = Style::AUTO,
    ) {
        NodeProperties::validate($this->nodeTag, $this->nodeAnchor);
        NodeProperties::validateCollectionStyle($this->style);
        if (!array_is_list($this->items)) {
            throw new \InvalidArgumentException('Sequence items must be a list.');
        }
        foreach ($this->items as $item) {
            if (!$item instanceof YamlNode) {
                throw new \InvalidArgumentException('Every sequence item must be a YAML node.');
            }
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
