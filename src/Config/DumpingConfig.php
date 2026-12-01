<?php

namespace MaxBeckers\YamlParser\Config;

use MaxBeckers\YamlParser\Format\Version;

final readonly class DumpingConfig
{
    public function __construct(
        public Version $version = Version::VERSION_1_2,
        public int $indent = 2,
        public bool $flowCollections = false,
        public bool $emitDocumentMarkers = false,
        public bool $emitDocumentEndMarker = false,
        public int $maxDepth = 128,
        public array $entityClasses = [],
    ) {
        if ($this->indent < 1 || $this->indent > 10) {
            throw new \InvalidArgumentException('indent must be between 1 and 10.');
        }

        if ($this->maxDepth < 1) {
            throw new \InvalidArgumentException('maxDepth must be greater than 0.');
        }

        foreach ($this->entityClasses as $className) {
            if (!is_string($className) || (!class_exists($className) && !interface_exists($className))) {
                throw new \InvalidArgumentException('Registered YAML entity classes must exist.');
            }
        }
    }
}
