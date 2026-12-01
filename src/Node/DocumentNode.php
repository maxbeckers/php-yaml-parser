<?php

namespace MaxBeckers\YamlParser\Node;

final readonly class DocumentNode
{
    /**
     * @param list<string> $directives
     */
    public function __construct(public YamlNode $root, public array $directives = [])
    {
        if (!array_is_list($this->directives)) {
            throw new \InvalidArgumentException('Document directives must be a list.');
        }
        $yamlDirectiveSeen = false;
        $tagHandles = [];
        foreach ($this->directives as $directive) {
            if (!is_string($directive)) {
                throw new \InvalidArgumentException('Document directives must be valid YAML or TAG directives.');
            }
            if (preg_match('/^%YAML\s+1\.[12]$/iD', $directive) === 1) {
                if ($yamlDirectiveSeen) {
                    throw new \InvalidArgumentException('A document may contain only one YAML version directive.');
                }
                $yamlDirectiveSeen = true;

                continue;
            }

            if (preg_match('/^%TAG\s+(!(?:[A-Za-z0-9_-]+!)?)\s+(\S+)$/iD', $directive, $matches) === 1) {
                if (isset($tagHandles[$matches[1]])) {
                    throw new \InvalidArgumentException("TAG handle '{$matches[1]}' is declared more than once.");
                }
                $tagHandles[$matches[1]] = true;

                continue;
            }

            if (preg_match('/^%(?:YAML|TAG)\s/i', $directive) !== 1) {
                throw new \InvalidArgumentException('Document directives must be valid YAML or TAG directives.');
            }

            throw new \InvalidArgumentException('Document directives must be valid YAML or TAG directives.');
        }
    }
}
