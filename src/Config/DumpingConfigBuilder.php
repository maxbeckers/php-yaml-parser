<?php

namespace MaxBeckers\YamlParser\Config;

use MaxBeckers\YamlParser\Format\Version;

final class DumpingConfigBuilder
{
    private Version $version = Version::VERSION_1_2;
    private int $indent = 2;
    private bool $flowCollections = false;
    private bool $emitDocumentMarkers = false;
    private bool $emitDocumentEndMarker = false;
    private int $maxDepth = 128;
    /** @var list<class-string> */
    private array $entityClasses = [];

    public static function create(): self
    {
        return new self();
    }

    public function withVersion(Version $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function withIndent(int $indent): self
    {
        $this->indent = $indent;

        return $this;
    }

    public function withFlowCollections(bool $flowCollections): self
    {
        $this->flowCollections = $flowCollections;

        return $this;
    }

    public function withDocumentMarkers(bool $emitDocumentMarkers, bool $emitDocumentEndMarker = false): self
    {
        $this->emitDocumentMarkers = $emitDocumentMarkers;
        $this->emitDocumentEndMarker = $emitDocumentEndMarker;

        return $this;
    }

    public function withMaxDepth(int $maxDepth): self
    {
        $this->maxDepth = $maxDepth;

        return $this;
    }

    /**
     * @param class-string $className
     */
    public function withEntityClass(string $className): self
    {
        $this->entityClasses[] = $className;

        return $this;
    }

    public function build(): DumpingConfig
    {
        return new DumpingConfig(
            version: $this->version,
            indent: $this->indent,
            flowCollections: $this->flowCollections,
            emitDocumentMarkers: $this->emitDocumentMarkers,
            emitDocumentEndMarker: $this->emitDocumentEndMarker,
            maxDepth: $this->maxDepth,
            entityClasses: array_values(array_unique($this->entityClasses)),
        );
    }
}
