<?php

namespace MaxBeckers\YamlParser\Attribute;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class YamlName
{
    public function __construct(public string $name)
    {
        if ($this->name === '') {
            throw new \InvalidArgumentException('A YAML property name cannot be empty.');
        }
    }
}
