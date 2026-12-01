<?php

namespace MaxBeckers\YamlParser\Node;

use MaxBeckers\YamlParser\Format\Style;

final readonly class MappingNode implements YamlNode
{
    /**
     * @param list<array{0: YamlNode, 1: YamlNode}> $pairs
     */
    public function __construct(
        public array $pairs,
        private ?string $nodeTag = null,
        private ?string $nodeAnchor = null,
        public string $style = Style::AUTO,
    ) {
        NodeProperties::validate($this->nodeTag, $this->nodeAnchor);
        NodeProperties::validateCollectionStyle($this->style);
        if (!array_is_list($this->pairs)) {
            throw new \InvalidArgumentException('Mapping pairs must be a list.');
        }
        foreach ($this->pairs as $pair) {
            if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2
                || !$pair[0] instanceof YamlNode || !$pair[1] instanceof YamlNode
            ) {
                throw new \InvalidArgumentException('Each mapping pair must contain a YAML key node and value node.');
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
