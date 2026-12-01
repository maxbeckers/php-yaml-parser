<?php

namespace MaxBeckers\YamlParser\Metadata;

use MaxBeckers\YamlParser\Node\NodeMetadata;

final class MetadataProvider
{
    /** @var \SplObjectStorage<\ArrayObject, MetadataNode|false>|null */
    private ?\SplObjectStorage $anchoredNodes = null;
    /** @var array<string, MetadataNode|false> */
    private array $namedAnchors = [];
    private ?string $boundValueFingerprint;
    /**
     * @param list<MetadataNode> $documentMetadataNodes one metadata tree per parsed document
     * @param array<string, int> $anchorCounts occurrences in the parsed stream
     */
    public function __construct(
        private readonly array $documentMetadataNodes,
        private readonly bool $stripWrapperOnSingleItem = true,
        private readonly mixed $parsedValue = null,
        private readonly array $anchorCounts = [],
        private readonly mixed $boundValue = null,
        private readonly bool $hasBoundValue = false,
        ?string $boundValueFingerprint = null,
    ) {
        $this->boundValueFingerprint = $this->hasBoundValue
            ? ($boundValueFingerprint ?? self::fingerprint($this->boundValue))
            : null;
    }

    public static function fingerprint(mixed $value): ?string
    {
        $context = hash_init('sha256');
        if (!self::fingerprintValue($value, new \SplObjectStorage(), 0, $context)) {
            return null;
        }

        return hash_final($context);
    }

    public function isCompatibleValue(mixed $value): bool
    {
        if (!$this->hasBoundValue || $this->boundValueFingerprint === null) {
            return false;
        }

        return self::fingerprint($value) === $this->boundValueFingerprint;
    }

    public function getMetadata(array|string|int|null $path = []): ?NodeMetadata
    {
        return $this->resolveNode($this->normalizePath($path))?->getOwnMetadata();
    }

    /**
     * Return the syntactic kind of a node, or null when it is unavailable.
     *
     * Alias nodes are reported as unknown rather than as scalars: their
     * resolved values may be collections and their metadata has no child tree.
     *
     * @return 'mapping'|'sequence'|'scalar'|null
     */
    public function getNodeKind(array|string|int|null $path = []): ?string
    {
        $node = $this->resolveNode($this->normalizePath($path));
        if ($node === null || $node->getOwnMetadata()?->getAlias() !== null) {
            return null;
        }
        if ($node->isMapping()) {
            return 'mapping';
        }
        if ($node->isSequence()) {
            return 'sequence';
        }

        return $node->getOwnMetadata() === null ? null : 'scalar';
    }

    /**
     * Return the resolved value's kind when collection aliases retain object identity.
     * Merge keys are followed when their sources and anchor names are unambiguous.
     * Alias and merge descendants have no syntactic source metadata at their location.
     *
     * @return 'mapping'|'sequence'|'scalar'|null
     */
    public function getResolvedNodeKind(array|string|int|null $path = []): ?string
    {
        if ($this->anchoredNodes === null) {
            $this->anchoredNodes = new \SplObjectStorage();
            $root = $this->getRootNodeForPublicValue();
            if ($root !== null) {
                $this->indexNamedAnchors($root);
            }
            $this->indexAnchors($this->parsedValue, $this->getRootNodeForPublicValue());
        }
        $node = $this->getRootNodeForPublicValue();
        $value = $this->parsedValue;
        foreach ($this->normalizePath($path) as $segment) {
            $node = $this->resolvedNode($node, $value);
            if ($node === null || (!is_array($value) && !$value instanceof \ArrayObject)) {
                return null;
            }
            $items = $value instanceof \ArrayObject ? $value->getArrayCopy() : $value;
            if (!array_key_exists($segment, $items)) {
                return null;
            }
            $node = $node->isMapping() ? $this->resolvedMappingValueNode($node, $segment)
                : ($node->isSequence() && $this->toIndex($segment) !== null ? $node->getSequenceItemNode($this->toIndex($segment)) : null);
            $value = $items[$segment];
        }
        if ($node?->getOwnMetadata()?->getAlias() !== null && !is_array($value) && !$value instanceof \ArrayObject) {
            return 'scalar';
        }
        $node = $this->resolvedNode($node, $value);
        if ($node === null) {
            return null;
        }

        return $node->isMapping() ? 'mapping' : ($node->isSequence() ? 'sequence' : ($node->getOwnMetadata() !== null ? 'scalar' : null));
    }

    private function resolvedNode(?MetadataNode $node, mixed $value): ?MetadataNode
    {
        if ($node === null) {
            return null;
        }
        if ($value instanceof \ArrayObject && $this->anchoredNodes !== null
            && $this->anchoredNodes->offsetExists($value) && $this->anchoredNodes[$value] === false) {
            return null;
        }
        if ($node->getOwnMetadata()?->getAlias() === null) {
            return $node;
        }
        if (!$value instanceof \ArrayObject || $this->anchoredNodes === null || !$this->anchoredNodes->offsetExists($value)) {
            return null;
        }
        $resolved = $this->anchoredNodes[$value];

        return $resolved instanceof MetadataNode ? $resolved : null;
    }

    private function indexAnchors(mixed $value, ?MetadataNode $node): void
    {
        if ($node === null || $node->getOwnMetadata()?->getAlias() !== null) {
            return;
        }
        if (!is_array($value) && !$value instanceof \ArrayObject) {
            return;
        }
        if ($value instanceof \ArrayObject && $node->getOwnMetadata()?->getAnchor() !== null) {
            // Reused collection anchors can resolve to the same object with different syntactic trees.
            if ($this->anchoredNodes->offsetExists($value)) {
                $this->anchoredNodes[$value] = false;
            } else {
                $this->anchoredNodes[$value] = $node;
            }
        }
        foreach ($value as $key => $child) {
            $childNode = $node->isMapping() ? $node->getMappingValueNode($key)
                : ($node->isSequence() && is_int($key) ? $node->getSequenceItemNode($key) : null);
            $this->indexAnchors($child, $childNode);
        }
    }

    private function indexNamedAnchors(MetadataNode $node): void
    {
        $name = $node->getOwnMetadata()?->getAnchor();
        if ($name !== null) {
            $this->namedAnchors[$name] = ($this->anchorCounts[$name] ?? 0) === 1
                && !array_key_exists($name, $this->namedAnchors) ? $node : false;
        }
        foreach ($node->getValueNodes() as $child) {
            $this->indexNamedAnchors($child);
        }
    }

    private function resolvedMappingValueNode(MetadataNode $node, int|string $key): ?MetadataNode
    {
        $unknown = false;
        $visited = new \SplObjectStorage();

        return $this->findMergedValueNode($node, $key, $visited, $unknown);
    }

    /** @param \SplObjectStorage<MetadataNode, null> $visited */
    private function findMergedValueNode(MetadataNode $node, int|string $key, \SplObjectStorage $visited, bool &$unknown): ?MetadataNode
    {
        $direct = $node->getMappingValueNode($key);
        if ($direct !== null) {
            return $direct;
        }
        if ($visited->offsetExists($node)) {
            $unknown = true;

            return null;
        }
        $merge = $node->getMappingValueNode('<<');
        if ($merge === null) {
            return null;
        }
        $visited->offsetSet($node);
        try {
            $sources = $merge->isSequence() ? $merge->getValueNodes() : [$merge];
            foreach ($sources as $source) {
                $name = $source->getOwnMetadata()?->getAlias();
                if ($name !== null) {
                    $source = $this->namedAnchors[$name] ?? null;
                }
                if (!$source instanceof MetadataNode || !$source->isMapping()) {
                    $unknown = true;

                    return null;
                }
                $result = $this->findMergedValueNode($source, $key, $visited, $unknown);
                if ($result !== null || $unknown) {
                    return $result;
                }
            }
        } finally {
            $visited->offsetUnset($node);
        }

        return null;
    }

    public function getKeyMetadata(array|string|int|null $path): ?NodeMetadata
    {
        $normalizedPath = $this->normalizePath($path);
        if ($normalizedPath === []) {
            return null;
        }

        $key = array_pop($normalizedPath);
        $parentNode = $this->resolveNode($normalizedPath);

        if ($parentNode === null || !$parentNode->isMapping()) {
            return null;
        }

        return $parentNode->getMappingKeyMetadata($key);
    }

    public function hasMetadata(array|string|int|null $path = []): bool
    {
        return $this->getMetadata($path) !== null;
    }

    public function getValueWithMetadata(mixed $value, array|string|int|null $path = []): ValueWithMetadata
    {
        $normalizedPath = $this->normalizePath($path);

        return new ValueWithMetadata(
            $this->extractValue($value, $normalizedPath),
            $this->getMetadata($normalizedPath),
        );
    }

    /**
     * @param array<int, int|string> $path
     */
    private function resolveNode(array $path): ?MetadataNode
    {
        $current = $this->getRootNodeForPublicValue();

        foreach ($path as $segment) {
            if ($current === null) {
                return null;
            }

            if ($current->isSequence()) {
                $index = $this->toIndex($segment);
                if ($index === null) {
                    return null;
                }

                $current = $current->getSequenceItemNode($index);
                continue;
            }

            if ($current->isMapping()) {
                $current = $current->getMappingValueNode($segment);
                continue;
            }

            return null;
        }

        return $current;
    }

    private function getRootNodeForPublicValue(): ?MetadataNode
    {
        if ($this->stripWrapperOnSingleItem && count($this->documentMetadataNodes) === 1) {
            return $this->documentMetadataNodes[0] ?? null;
        }

        return MetadataNode::sequence($this->documentMetadataNodes, null);
    }

    /**
     * @param array<int, int|string> $path
     */
    private function extractValue(mixed $value, array $path): mixed
    {
        $current = $value;

        foreach ($path as $segment) {
            if ($current instanceof \ArrayObject) {
                $arrayCopy = $current->getArrayCopy();
                if (array_key_exists($segment, $arrayCopy)) {
                    $current = $arrayCopy[$segment];
                    continue;
                }

                $stringSegment = (string) $segment;
                if (!array_key_exists($stringSegment, $arrayCopy)) {
                    return null;
                }

                $current = $arrayCopy[$stringSegment];
                continue;
            }

            if (is_array($current)) {
                if (array_key_exists($segment, $current)) {
                    $current = $current[$segment];
                    continue;
                }

                $stringSegment = (string) $segment;
                if (!array_key_exists($stringSegment, $current)) {
                    return null;
                }

                $current = $current[$stringSegment];
                continue;
            }

            return null;
        }

        return $current;
    }

    /**
     * @return array<int, int|string>
     */
    private function normalizePath(array|string|int|null $path): array
    {
        if ($path === null || $path === '') {
            return [];
        }

        if (is_int($path)) {
            return [$path];
        }

        if (is_string($path)) {
            return array_map(
                static fn (string $segment): int|string => ctype_digit($segment) ? (int) $segment : $segment,
                array_values(array_filter(explode('.', $path), static fn (string $segment): bool => $segment !== '')),
            );
        }

        return array_map(
            static fn (mixed $segment): int|string => is_int($segment) ? $segment : (string) $segment,
            $path,
        );
    }

    private function toIndex(int|string $segment): ?int
    {
        if (is_int($segment)) {
            return $segment;
        }

        return ctype_digit($segment) ? (int) $segment : null;
    }

    private static function fingerprintValue(mixed $value, \SplObjectStorage $objects, int $depth, \HashContext $context): bool
    {
        if ($depth > 256) {
            return false;
        }
        if (is_float($value)) {
            hash_update($context, 'float:' . pack('d', $value));

            return true;
        }
        if (is_scalar($value) || $value === null) {
            hash_update($context, 'scalar:' . serialize($value));

            return true;
        }
        if (is_array($value)) {
            hash_update($context, 'array:' . count($value) . ':');
            foreach ($value as $key => $item) {
                hash_update($context, serialize($key));
                if (!self::fingerprintValue($item, $objects, $depth + 1, $context)) {
                    return false;
                }
            }

            return true;
        }
        if (!$value instanceof \ArrayObject && !$value instanceof \stdClass) {
            return false;
        }
        if ($objects->offsetExists($value)) {
            hash_update($context, 'reference:' . $objects[$value] . ':');

            return true;
        }

        $objectIndex = count($objects);
        $objects[$value] = $objectIndex;
        $items = $value instanceof \ArrayObject ? $value->getArrayCopy() : get_object_vars($value);
        hash_update($context, 'object:' . serialize($value::class) . spl_object_id($value) . ':');

        return self::fingerprintValue($items, $objects, $depth + 1, $context);
    }
}
