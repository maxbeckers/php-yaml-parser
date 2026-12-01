<?php

namespace MaxBeckers\YamlParser\Node;

final readonly class AliasNode implements YamlNode
{
    public function __construct(public string $name)
    {
        NodeProperties::validateAnchor($this->name);
    }

    public function tag(): ?string
    {
        return null;
    }

    public function anchor(): ?string
    {
        return null;
    }
}
