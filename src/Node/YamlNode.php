<?php

namespace MaxBeckers\YamlParser\Node;

interface YamlNode
{
    public function tag(): ?string;

    public function anchor(): ?string;
}
