<?php

namespace MaxBeckers\YamlParser\Attribute;

use MaxBeckers\YamlParser\Node\NodeProperties;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
final readonly class YamlTag
{
    public function __construct(public string $tag)
    {
        if (!NodeProperties::isValidTag($this->tag)) {
            throw new \InvalidArgumentException("Invalid YAML tag: {$this->tag}");
        }
    }
}
