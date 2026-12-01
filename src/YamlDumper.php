<?php

namespace MaxBeckers\YamlParser;

use MaxBeckers\YamlParser\Config\DumpingConfig;
use MaxBeckers\YamlParser\Exception\YamlDumperException;
use MaxBeckers\YamlParser\Attribute\YamlIgnore;
use MaxBeckers\YamlParser\Attribute\YamlName;
use MaxBeckers\YamlParser\Attribute\YamlStyle;
use MaxBeckers\YamlParser\Attribute\YamlTag;
use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Format\Version;
use MaxBeckers\YamlParser\Metadata\MetadataProvider;
use MaxBeckers\YamlParser\Parser\FastScalarResolver;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\DocumentNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\NodeProperties;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use MaxBeckers\YamlParser\Node\StreamNode;
use MaxBeckers\YamlParser\Node\YamlNode;

final class YamlDumper
{
    private const FLOAT_ROUND_TRIP_DIGITS = 17;
    private const TRIM_CHARACTERS = " \t\n\r\0\x0B";

    /** @var array<string, string> */
    private array $graphAnchors = [];
    /** @var array<string, true> */
    private array $usedGraphAnchorNames = [];
    private int $nextGraphAnchor = 1;
    /** @var \SplObjectStorage<object, int> */
    private \SplObjectStorage $objectReferenceCounts;
    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $expandedObjects;
    /** @var \SplObjectStorage<object, string> */
    private \SplObjectStorage $objectAnchorNames;
    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $emittedObjects;
    /** @var array<string, true> */
    private array $arrayReferenceIds = [];
    private int $nextGeneratedAnchor = 1;
    private ?MetadataProvider $metadataProvider = null;
    /** @var array<class-string, array{tag: ?string, style: string, declaredNames: list<string>, properties: list<array{name: string, property: \ReflectionProperty, tag: ?string, style: ?string, chomping: string}>}> */
    private array $entityDescriptors = [];
    /** @var \SplObjectStorage<object, string> */
    private \SplObjectStorage $entityAnchors;
    private int $nextEntityAnchor = 1;
    private bool $containsRegisteredEntity = false;
    private Version $scalarVersion;

    public function __construct(private readonly DumpingConfig $config = new DumpingConfig())
    {
        $this->scalarVersion = $config->version;
        $this->resetValueGraph();
    }

    public function dump(mixed $value): string
    {
        $this->metadataProvider = null;
        $this->prepareValueGraph($value);
        if ($this->containsRegisteredEntity) {
            return $this->formatEntityDocument($value);
        }

        return $this->formatDocument($value, $this->config->emitDocumentMarkers);
    }

    public function dumpWithMetadata(mixed $value, MetadataProvider $metadataProvider): string
    {
        if (!$metadataProvider->isCompatibleValue($value)) {
            throw new YamlDumperException('Metadata does not belong to this unmodified parse result.');
        }

        $this->metadataProvider = $metadataProvider;
        try {
            $this->prepareValueGraph($value);
            if ($this->containsRegisteredEntity) {
                return $this->formatEntityDocument($value);
            }

            return $this->formatDocument($value, $this->config->emitDocumentMarkers);
        } finally {
            $this->metadataProvider = null;
        }
    }

    /**
     * @param array<int|string, mixed> $items
     */
    /**
     * @param array<int|string> $metadataPath
     */
    private function renderObjectCollection(object $object, array $items, int $depth, string $path, array $metadataPath): string
    {
        $prefix = '';
        if (($this->objectReferenceCounts[$object] ?? 0) > 1) {
            if ($this->emittedObjects->offsetExists($object)) {
                return '*' . $this->objectAnchorNames[$object];
            }

            $anchor = 'yaml' . $this->nextGeneratedAnchor++;
            $this->objectAnchorNames[$object] = $anchor;
            $this->emittedObjects->offsetSet($object);
            $prefix = '&' . $anchor;
        }

        $isSequence = $object instanceof \ArrayObject && array_is_list($items);
        $isSequence = $this->resolveCollectionKind($items, $isSequence, $path, $metadataPath);
        $collection = $this->renderCollection($items, $isSequence, $depth, $path, $metadataPath, $object instanceof \stdClass);
        if ($prefix === '') {
            return $collection;
        }

        return $this->isMultilineCollection($object)
            ? $prefix . "\n" . $collection
            : $prefix . ' ' . $collection;
    }

    public function dumpNode(YamlNode $node): string
    {
        $this->resetGraphAnchors();
        $document = $this->renderGraphNode($node, 0, '$');

        return ($this->config->emitDocumentMarkers ? "---\n" : '')
            . $document
            . ($this->config->emitDocumentEndMarker ? "\n...\n" : "\n");
    }

    private function prepareValueGraph(mixed $value): void
    {
        $this->resetValueGraph();
        $this->scanValueGraph($value, 0, '$');
        $this->entityAnchors = new \SplObjectStorage();
        $this->nextEntityAnchor = 1;
    }

    private function resetValueGraph(): void
    {
        $this->objectReferenceCounts = new \SplObjectStorage();
        $this->expandedObjects = new \SplObjectStorage();
        $this->objectAnchorNames = new \SplObjectStorage();
        $this->emittedObjects = new \SplObjectStorage();
        $this->arrayReferenceIds = [];
        $this->nextGeneratedAnchor = 1;
        $this->containsRegisteredEntity = false;
        $this->entityAnchors = new \SplObjectStorage();
        $this->nextEntityAnchor = 1;
    }

    private function scanValueGraph(mixed $value, int $depth, string $path): void
    {
        if ($depth > $this->config->maxDepth) {
            throw new YamlDumperException("Maximum dumping depth of {$this->config->maxDepth} exceeded at {$path}.");
        }

        if ($value instanceof \ArrayObject || $value instanceof \stdClass || $this->isRegisteredEntity($value)) {
            if ($this->isRegisteredEntity($value)) {
                $this->containsRegisteredEntity = true;
            }
            $this->objectReferenceCounts[$value] = ($this->objectReferenceCounts[$value] ?? 0) + 1;
            if ($this->expandedObjects->offsetExists($value)) {
                return;
            }

            $this->expandedObjects->offsetSet($value);
            $children = $value instanceof \ArrayObject
                ? $value->getArrayCopy()
                : ($value instanceof \stdClass ? get_object_vars($value) : $this->entityProperties($value));
            foreach ($children as $key => $child) {
                $this->scanValueGraph($child, $depth + 1, $this->childPath($path, $key));
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $reference = \ReflectionReference::fromArrayElement($value, $key);
                if ($reference !== null && is_array($child)) {
                    $referenceId = bin2hex($reference->getId());
                    if (isset($this->arrayReferenceIds[$referenceId])) {
                        throw new YamlDumperException(
                            "Shared or recursive PHP array identity cannot be represented at {$this->childPath($path, $key)}; use explicit YAML nodes.",
                        );
                    }
                    $this->arrayReferenceIds[$referenceId] = true;
                }
                $this->scanValueGraph($child, $depth + 1, $this->childPath($path, $key));
            }
        }
    }

    public function dumpStream(StreamNode $stream): string
    {
        if ($stream->documents === []) {
            return '';
        }

        $markersRequired = count($stream->documents) > 1 || $this->config->emitDocumentMarkers;
        $output = [];
        try {
            foreach ($stream->documents as $index => $document) {
                $this->scalarVersion = $this->documentVersion($document);
                $this->resetGraphAnchors();
                $this->entityAnchors = new \SplObjectStorage();
                $this->nextEntityAnchor = 1;
                $this->validateDocumentTagHandles($document);
                $rendered = $this->renderGraphNode($document->root, 0, '$');
                $nextDocument = $stream->documents[$index + 1] ?? null;
                $endMarker = $this->config->emitDocumentEndMarker
                    || ($nextDocument !== null && $nextDocument->directives !== []);
                $output[] = $this->renderGraphDocument($document, $rendered, $markersRequired, $endMarker);
            }
        } finally {
            $this->scalarVersion = $this->config->version;
        }

        return implode('', $output);
    }

    private function documentVersion(DocumentNode $document): Version
    {
        foreach ($document->directives as $directive) {
            if (preg_match('/^%YAML\s+(1\.[12])$/iD', $directive, $matches) === 1) {
                return Version::from($matches[1]);
            }
        }

        return $this->config->version;
    }

    private function validateDocumentTagHandles(DocumentNode $document): void
    {
        $handles = ['!' => true, '!!' => true];
        foreach ($document->directives as $directive) {
            if (preg_match('/^%TAG\s+(!(?:[A-Za-z0-9_-]+!)?)\s+/i', $directive, $matches) === 1) {
                $handles[$matches[1]] = true;
            }
        }

        $nodes = [$document->root];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $tag = $node->tag();
            if ($tag !== null && preg_match('/^(![A-Za-z0-9_-]+!)/', $tag, $matches) === 1
                && !isset($handles[$matches[1]])
            ) {
                throw new YamlDumperException("Tag handle '{$matches[1]}' is not declared for this document.");
            }

            if ($node instanceof SequenceNode) {
                array_push($nodes, ...$node->items);
            } elseif ($node instanceof MappingNode) {
                foreach ($node->pairs as [$key, $value]) {
                    $nodes[] = $key;
                    $nodes[] = $value;
                }
            }
        }
    }

    private function renderGraphDocument(DocumentNode $document, string $rendered, bool $markersRequired, bool $endMarker): string
    {
        $directives = $document->directives === [] ? '' : implode("\n", $document->directives) . "\n";
        $startMarker = $markersRequired || $document->directives !== [];

        return $directives
            . ($startMarker ? "---\n" : '')
            . $rendered
            . ($endMarker ? "\n...\n" : "\n");
    }

    /**
     * Dump an explicit stream. The iterable itself is never treated as a root sequence.
     *
     * @param iterable<mixed> $documents
     */
    public function dumpDocuments(iterable $documents): string
    {
        $renderedDocuments = [];
        foreach ($documents as $document) {
            $this->prepareValueGraph($document);
            if ($this->containsRegisteredEntity) {
                $this->resetGraphAnchors();
                $renderedDocuments[] = $this->renderGraphNode(
                    $this->valueToGraphNode($document, 0, '$', []),
                    0,
                    '$',
                );
            } else {
                $renderedDocuments[] = $this->render($document, 0, '$', []);
            }
        }

        if ($renderedDocuments === []) {
            return '';
        }

        $markersRequired = count($renderedDocuments) > 1 || $this->config->emitDocumentMarkers;
        $output = [];
        foreach ($renderedDocuments as $document) {
            $output[] = ($markersRequired ? "---\n" : '')
                . $document
                . ($this->config->emitDocumentEndMarker ? "\n...\n" : "\n");
        }

        return implode('', $output);
    }

    private function formatEntityDocument(mixed $value): string
    {
        $this->resetGraphAnchors();
        $node = $this->valueToGraphNode($value, 0, '$', []);
        $document = $this->renderGraphNode($node, 0, '$');

        return ($this->config->emitDocumentMarkers ? "---\n" : '')
            . $document
            . ($this->config->emitDocumentEndMarker ? "\n...\n" : "\n");
    }

    /**
     * @param array<int|string> $metadataPath
     */
    private function valueToGraphNode(mixed $value, int $depth, string $path, array $metadataPath): YamlNode
    {
        if ($depth > $this->config->maxDepth) {
            throw new YamlDumperException("Maximum dumping depth of {$this->config->maxDepth} exceeded at {$path}.");
        }

        if (is_scalar($value) || $value === null) {
            return new ScalarNode($value);
        }

        if (is_array($value)) {
            $isSequence = $this->resolveCollectionKind($value, array_is_list($value), $path, $metadataPath);
            if ($isSequence) {
                $items = [];
                foreach ($value as $index => $item) {
                    $items[] = $this->valueToGraphNode($item, $depth + 1, $this->childPath($path, $index), [...$metadataPath, $index]);
                }

                return new SequenceNode($items);
            }

            $pairs = [];
            foreach ($value as $key => $item) {
                $pairs[] = [
                    new ScalarNode($key),
                    $this->valueToGraphNode($item, $depth + 1, $this->childPath($path, $key), [...$metadataPath, $key]),
                ];
            }

            return new MappingNode($pairs);
        }

        if ($value instanceof \ArrayObject) {
            $items = $value->getArrayCopy();
            $isSequence = $this->resolveCollectionKind($items, array_is_list($items), $path, $metadataPath);

            return $this->valueObjectToGraphNode(
                $value,
                fn (?string $anchor): YamlNode => $isSequence
                    ? new SequenceNode(
                        array_map(
                            fn (int|string $key, mixed $item): YamlNode => $this->valueToGraphNode(
                                $item,
                                $depth + 1,
                                $this->childPath($path, $key),
                                [...$metadataPath, $key],
                            ),
                            array_keys($items),
                            array_values($items),
                        ),
                        nodeAnchor: $anchor,
                    )
                    : new MappingNode(
                        array_map(
                            fn (int|string $key, mixed $item): array => [
                                new ScalarNode($key),
                                $this->valueToGraphNode(
                                    $item,
                                    $depth + 1,
                                    $this->childPath($path, $key),
                                    [...$metadataPath, $key],
                                ),
                            ],
                            array_keys($items),
                            array_values($items),
                        ),
                        nodeAnchor: $anchor,
                    ),
            );
        }

        if ($value instanceof \stdClass) {
            return $this->valueObjectToGraphNode(
                $value,
                fn (?string $anchor): YamlNode => new MappingNode(
                    array_map(
                        fn (int|string $key, mixed $item): array => [
                            new ScalarNode((string) $key),
                            $this->valueToGraphNode($item, $depth + 1, $this->childPath($path, $key), [...$metadataPath, $key]),
                        ],
                        array_keys(get_object_vars($value)),
                        array_values(get_object_vars($value)),
                    ),
                    nodeAnchor: $anchor,
                ),
            );
        }

        if ($this->isRegisteredEntity($value)) {
            $descriptor = $this->entityDescriptor($value);

            return $this->valueObjectToGraphNode(
                $value,
                function (?string $anchor) use ($value, $descriptor, $depth, $path, $metadataPath): YamlNode {
                    $pairs = [];
                    foreach ($this->entityEntries($value, $descriptor) as $entry) {
                        $propertyPath = $this->childPath($path, $entry['name']);
                        $node = $this->valueToGraphNode(
                            $entry['value'],
                            $depth + 1,
                            $propertyPath,
                            [...$metadataPath, $entry['name']],
                        );
                        $pairs[] = [
                            new ScalarNode($entry['name']),
                            $this->applyEntityPropertyAttributes(
                                $node,
                                $entry['tag'],
                                $entry['style'],
                                $entry['chomping'],
                                $propertyPath,
                            ),
                        ];
                    }

                    return new MappingNode(
                        $pairs,
                        $descriptor['tag'],
                        $anchor,
                        $descriptor['style'],
                    );
                },
            );
        }

        throw new YamlDumperException('Unsupported PHP value of type ' . get_debug_type($value) . " at {$path}.");
    }

    /**
     * @param \Closure(?string): YamlNode $createNode
     */
    private function valueObjectToGraphNode(object $object, \Closure $createNode): YamlNode
    {
        $anchor = null;
        if (($this->objectReferenceCounts[$object] ?? 0) > 1) {
            if ($this->entityAnchors->offsetExists($object)) {
                return new AliasNode($this->entityAnchors[$object]);
            }
            $anchor = 'yamlEntity' . $this->nextEntityAnchor++;
            $this->entityAnchors[$object] = $anchor;
        }

        return $createNode($anchor);
    }

    private function applyEntityPropertyAttributes(
        YamlNode $node,
        ?string $tag,
        ?string $style,
        string $chomping,
        string $path,
    ): YamlNode {
        if ($node instanceof AliasNode) {
            if ($tag !== null || $style !== null) {
                throw new YamlDumperException("Tag and style attributes cannot decorate an alias at {$path}.");
            }

            return $node;
        }

        if ($node instanceof ScalarNode) {
            if ($style !== null && !in_array($style, Style::SCALAR, true)) {
                throw new YamlDumperException("Collection style cannot be applied to a scalar at {$path}.");
            }

            return new ScalarNode(
                $node->value,
                $tag ?? $node->tag(),
                $node->anchor(),
                $style ?? $node->style,
                $node->sourceValue,
                $style === null ? $node->chomping : $chomping,
            );
        }

        if ($style !== null && !in_array($style, Style::COLLECTION, true)) {
            throw new YamlDumperException("Scalar style cannot be applied to a collection at {$path}.");
        }

        if ($node instanceof SequenceNode) {
            return new SequenceNode($node->items, $tag ?? $node->tag(), $node->anchor(), $style ?? $node->style);
        }

        if ($node instanceof MappingNode) {
            return new MappingNode($node->pairs, $tag ?? $node->tag(), $node->anchor(), $style ?? $node->style);
        }

        throw new YamlDumperException("Unsupported entity property node at {$path}.");
    }

    private function isRegisteredEntity(mixed $value): bool
    {
        if (!is_object($value) || $value instanceof \ArrayObject || $value instanceof \stdClass) {
            return false;
        }

        foreach ($this->config->entityClasses as $className) {
            if ($value instanceof $className) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function entityProperties(object $entity): array
    {
        $properties = [];
        foreach ($this->entityEntries($entity, $this->entityDescriptor($entity)) as $entry) {
            $properties[$entry['name']] = $entry['value'];
        }

        return $properties;
    }

    /**
     * @param array{tag: ?string, style: string, declaredNames: list<string>, properties: list<array{name: string, property: \ReflectionProperty, tag: ?string, style: ?string, chomping: string}>} $descriptor
     *
     * @return list<array{name: string, value: mixed, tag: ?string, style: ?string, chomping: string}>
     */
    private function entityEntries(object $entity, array $descriptor): array
    {
        $entries = [];
        $declaredNames = array_fill_keys($descriptor['declaredNames'], true);
        $outputNames = [];
        foreach ($descriptor['properties'] as $property) {
            if (!$property['property']->isInitialized($entity)) {
                continue;
            }
            $outputNames[$property['name']] = true;
            $entries[] = [
                'name' => $property['name'],
                'value' => $property['property']->getValue($entity),
                'tag' => $property['tag'],
                'style' => $property['style'],
                'chomping' => $property['chomping'],
            ];
        }

        foreach (get_mangled_object_vars($entity) as $name => $value) {
            if ((is_string($name) && str_starts_with($name, "\0")) || isset($declaredNames[$name])) {
                continue;
            }
            if (isset($outputNames[$name])) {
                throw new YamlDumperException(
                    "Duplicate YAML property name '{$name}' in entity class " . $entity::class . '.',
                );
            }

            $outputNames[$name] = true;
            $entries[] = ['name' => (string) $name, 'value' => $value, 'tag' => null, 'style' => null, 'chomping' => Chomping::AUTO];
        }

        return $entries;
    }

    /**
     * @return array{tag: ?string, style: string, declaredNames: list<string>, properties: list<array{name: string, property: \ReflectionProperty, tag: ?string, style: ?string, chomping: string}>}
     */
    private function entityDescriptor(object $entity): array
    {
        $className = $entity::class;
        if (isset($this->entityDescriptors[$className])) {
            return $this->entityDescriptors[$className];
        }

        $class = new \ReflectionClass($entity);
        if ($class->isInternal() || $entity instanceof \DateTimeInterface) {
            throw new YamlDumperException(
                "Internal objects and DateTimeInterface require an explicit dumper-side handler: {$className}.",
            );
        }
        $classTag = $this->attributeInstance($class->getAttributes(YamlTag::class));
        $classStyle = $this->attributeInstance($class->getAttributes(YamlStyle::class));
        $style = $classStyle?->style ?? Style::AUTO;
        if (!in_array($style, Style::COLLECTION, true)) {
            throw new YamlDumperException("Scalar style cannot be applied to entity class {$className}.");
        }

        $properties = [];
        $declaredNames = [];
        $outputNames = [];
        foreach ($this->publicEntityProperties($class) as $property) {
            $declaredNames[] = $property->getName();
            if ($property->isStatic() || $property->getAttributes(YamlIgnore::class) !== []) {
                continue;
            }
            if (method_exists($property, 'getHooks') && $property->getHooks() !== []) {
                throw new YamlDumperException(
                    "Hooked property {$className}::\${$property->getName()} cannot be serialized; mark it with YamlIgnore.",
                );
            }

            $nameAttribute = $this->attributeInstance($property->getAttributes(YamlName::class));
            $tagAttribute = $this->attributeInstance($property->getAttributes(YamlTag::class));
            $styleAttribute = $this->attributeInstance($property->getAttributes(YamlStyle::class));
            $name = $nameAttribute?->name ?? $property->getName();
            if (array_key_exists($name, $outputNames)) {
                throw new YamlDumperException("Duplicate YAML property name '{$name}' in entity class {$className}.");
            }
            $outputNames[$name] = true;
            $properties[] = [
                'name' => $name,
                'property' => $property,
                'tag' => $tagAttribute?->tag,
                'style' => $styleAttribute?->style,
                'chomping' => $styleAttribute?->chomping ?? Chomping::AUTO,
            ];
        }

        return $this->entityDescriptors[$className] = [
            'tag' => $classTag?->tag,
            'style' => $style,
            'declaredNames' => $declaredNames,
            'properties' => $properties,
        ];
    }

    /**
     * @return list<\ReflectionProperty>
     */
    private function publicEntityProperties(\ReflectionClass $class): array
    {
        $hierarchy = [];
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            $hierarchy[] = $current;
        }

        $properties = [];
        foreach (array_reverse($hierarchy) as $declaringClass) {
            foreach ($declaringClass->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->getDeclaringClass()->getName() !== $declaringClass->getName()) {
                    continue;
                }

                $properties[$property->getName()] = $property;
            }
        }

        return array_values($properties);
    }

    /**
     * @template T of object
     *
     * @param list<\ReflectionAttribute<T>> $attributes
     *
     * @return T|null
     */
    private function attributeInstance(array $attributes): ?object
    {
        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    private function formatDocument(mixed $value, bool $emitStartMarker): string
    {
        $document = $this->render($value, 0, '$', []);

        return ($emitStartMarker ? "---\n" : '')
            . $document
            . ($this->config->emitDocumentEndMarker ? "\n...\n" : "\n");
    }

    /**
     * @param array<int|string> $metadataPath
     */
    private function render(mixed $value, int $depth, string $path, array $metadataPath): string
    {
        if ($depth > $this->config->maxDepth) {
            throw new YamlDumperException("Maximum dumping depth of {$this->config->maxDepth} exceeded at {$path}.");
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $this->renderScalar($value, $path);
        }

        if (is_string($value)) {
            if (preg_match('//u', $value) !== 1) {
                return '!!binary ' . $this->renderBinaryString($value);
            }

            return $this->renderString($value, $path);
        }

        if ($value instanceof \ArrayObject) {
            return $this->renderObjectCollection($value, $value->getArrayCopy(), $depth, $path, $metadataPath);
        }

        if ($value instanceof \stdClass) {
            return $this->renderObjectCollection($value, get_object_vars($value), $depth, $path, $metadataPath);
        }

        if (is_array($value)) {
            $isSequence = $this->resolveCollectionKind($value, array_is_list($value), $path, $metadataPath);

            return $this->renderCollection($value, $isSequence, $depth, $path, $metadataPath);
        }

        $type = get_debug_type($value);
        throw new YamlDumperException("Unsupported PHP value of type {$type} at {$path}.");
    }

    /**
     * @param array<int|string, mixed> $items
     */
    /**
     * @param array<int|string, mixed> $items
     * @param array<int|string> $metadataPath
     */
    private function renderCollection(array $items, bool $isSequence, int $depth, string $path, array $metadataPath, bool $stringKeys = false): string
    {
        if ($items === []) {
            return $isSequence ? '[]' : '{}';
        }

        if ($this->config->flowCollections) {
            return $this->renderFlowCollection($items, $isSequence, $depth, $path, $metadataPath, $stringKeys);
        }

        return $isSequence
            ? $this->renderBlockSequence($items, $depth, $path, $metadataPath)
            : $this->renderBlockMapping($items, $depth, $path, $metadataPath, $stringKeys);
    }

    /**
     * @param array<int|string, mixed> $items
     */
    /**
     * @param array<int|string, mixed> $items
     * @param array<int|string> $metadataPath
     */
    private function renderFlowCollection(array $items, bool $isSequence, int $depth, string $path, array $metadataPath, bool $stringKeys): string
    {
        $parts = [];
        foreach ($items as $key => $value) {
            $itemPath = $this->childPath($path, $key);
            if ($isSequence) {
                $parts[] = $this->render($value, $depth + 1, $itemPath, [...$metadataPath, $key]);
                continue;
            }

            $parts[] = $this->renderKey($stringKeys ? (string) $key : $key, $itemPath, true) . ': '
                . $this->render($value, $depth + 1, $itemPath, [...$metadataPath, $key]);
        }

        return ($isSequence ? '[' : '{') . implode(', ', $parts) . ($isSequence ? ']' : '}');
    }

    /**
     * @param array<int, mixed> $items
     */
    /**
     * @param array<int, mixed> $items
     * @param array<int|string> $metadataPath
     */
    private function renderBlockSequence(array $items, int $depth, string $path, array $metadataPath): string
    {
        $lines = [];
        $indent = str_repeat(' ', $depth * $this->config->indent);
        foreach ($items as $index => $value) {
            $itemPath = $this->childPath($path, $index);
            $rendered = $this->render($value, $depth + 1, $itemPath, [...$metadataPath, $index]);
            $blockCollection = $this->getBlockCollectionParts($value, $rendered);
            if ($blockCollection !== null) {
                [$anchor, $body] = $blockCollection;
                $lines[] = $indent . '-' . ($anchor === null ? '' : ' ' . $anchor);
                if ($body !== '') {
                    $lines[] = $body;
                }
            } else {
                $lines[] = $indent . '- ' . $rendered;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int|string, mixed> $items
     */
    /**
     * @param array<int|string, mixed> $items
     * @param array<int|string> $metadataPath
     */
    private function renderBlockMapping(array $items, int $depth, string $path, array $metadataPath, bool $stringKeys): string
    {
        $lines = [];
        $indent = str_repeat(' ', $depth * $this->config->indent);
        foreach ($items as $key => $value) {
            $itemPath = $this->childPath($path, $key);
            $renderedKey = $this->renderKey($stringKeys ? (string) $key : $key, $itemPath);
            $renderedValue = $this->render($value, $depth + 1, $itemPath, [...$metadataPath, $key]);
            $blockCollection = $this->getBlockCollectionParts($value, $renderedValue);
            if ($blockCollection !== null) {
                [$anchor, $body] = $blockCollection;
                $lines[] = $indent . $renderedKey . ':'
                    . ($anchor === null ? '' : ' ' . $anchor);
                if ($body !== '') {
                    $lines[] = $body;
                }
            } else {
                $lines[] = $indent . $renderedKey . ': ' . $renderedValue;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{?string, string}|null
     */
    private function getBlockCollectionParts(mixed $value, string $rendered): ?array
    {
        if (!$this->isMultilineCollection($value) || str_starts_with($rendered, '*')) {
            return null;
        }

        if (!$value instanceof \ArrayObject && !$value instanceof \stdClass) {
            return [null, $rendered];
        }
        if (!$this->objectAnchorNames->offsetExists($value)) {
            return [null, $rendered];
        }

        $anchor = $this->objectAnchorNames[$value];
        $prefix = '&' . $anchor . "\n";
        if (!str_starts_with($rendered, $prefix)) {
            return [null, $rendered];
        }

        return [$prefix === '' ? null : '&' . $anchor, substr($rendered, strlen($prefix))];
    }

    private function renderKey(int|string $key, string $path, bool $flowContext = false): string
    {
        if (is_int($key)) {
            return (string) $key;
        }

        if (preg_match('//u', $key) !== 1) {
            return '!!binary ' . $this->renderBinaryString($key);
        }

        return $this->renderString($key, $path . '<key>', $flowContext);
    }

    private function renderScalar(null|bool|int|float $value, string $path): string
    {
        if (is_float($value)) {
            if (is_nan($value)) {
                return '.nan';
            }
            if (is_infinite($value)) {
                return $value < 0 ? '-.inf' : '.inf';
            }

            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            if (!is_string($encoded)) {
                throw new YamlDumperException("Unable to encode float at {$path}.");
            }
            $bits = pack('d', $value);
            if (pack('d', (float) $encoded) !== $bits) {
                $encoded = sprintf('%.' . self::FLOAT_ROUND_TRIP_DIGITS . 'h', $value);
                if (strpbrk($encoded, '.eE') === false) {
                    $encoded .= '.0';
                }
                if (pack('d', (float) $encoded) !== $bits) {
                    throw new YamlDumperException("Unable to encode float without loss of precision at {$path}.");
                }
            }

            return $encoded;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        return (string) $value;
    }

    private function renderString(string $value, string $path, bool $flowContext = false): string
    {
        $value = $this->validateString($value, $path);

        if ($this->isPlainStringSafe($value, $flowContext)) {
            return $value;
        }

        if (preg_match('/[\x00-\x1F\x7F]|[\x{0080}-\x{0084}\x{0086}-\x{009F}\x{0085}\x{2028}\x{2029}]/u', $value) === 1) {
            return $this->renderValidatedDoubleQuotedString($value, $path);
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @param array<int|string, mixed> $items
     * @param array<int|string> $metadataPath
     */
    private function resolveCollectionKind(array $items, bool $defaultIsSequence, string $path, array $metadataPath): bool
    {
        if ($this->metadataProvider === null) {
            return $defaultIsSequence;
        }

        $kind = $this->metadataProvider->getNodeKind($metadataPath);
        if ($kind === null) {
            $kind = $this->metadataProvider->getResolvedNodeKind($metadataPath);
        }
        if ($kind !== 'mapping' && $kind !== 'sequence') {
            throw new YamlDumperException("Collection kind is unavailable or ambiguous at {$path}; use explicit YAML nodes.");
        }
        if ($kind === 'sequence' && !array_is_list($items)) {
            throw new YamlDumperException("Sequence metadata does not match the value shape at {$path}.");
        }

        return $kind === 'sequence';
    }

    private function isPlainStringSafe(string $value, bool $flowContext = false): bool
    {
        if ($value === '' || trim($value, self::TRIM_CHARACTERS) !== $value) {
            return false;
        }
        if ($value === '---' || $value === '...' || $value === '<<') {
            return false;
        }
        if (str_starts_with($value, "\xEF\xBB\xBF") || str_ends_with($value, ':')) {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7F]|[\x{0080}-\x{009F}\x{2028}\x{2029}]/u', $value) === 1) {
            return false;
        }
        if (str_contains('!&*{}[],#|>@`\'"%', $value[0]) || str_contains('-?:', $value[0])) {
            return false;
        }
        if (str_contains($value, ': ') || str_contains($value, ' #')) {
            return false;
        }
        if (($flowContext || $this->config->flowCollections) && strpbrk($value, ':,#[]{}?') !== false) {
            return false;
        }
        if (strcasecmp($value, 'null') === 0 || $value === '~') {
            return false;
        }
        if (str_contains($value, '_') && preg_match(
            '/^\+?(?:[0-9][0-9_]*|0[oOxX][0-9a-fA-F_]+|(?:[0-9][0-9_]*\.[0-9_]*|\.[0-9_]+)(?:[eE][+-]?[0-9]+)?|[0-9][0-9_]*[eE][+-]?[0-9]+)$/D',
            $value,
        ) === 1) {
            return false;
        }
        if ($this->scalarVersion === Version::VERSION_1_1
            && (in_array($value, ['y', 'Y', 'n', 'N'], true)
                || preg_match('/^\+?0b[01_]+$/iD', $value) === 1
                || preg_match('/^\d{4}-\d{1,2}-\d{1,2}(?:$|[Tt ]\d{2}:)|^\+?\d[\d_]*(?::[\d_]+)+(?:\.[\d_]*)?$/D', $value) === 1)
        ) {
            return false;
        }

        return FastScalarResolver::resolve($this->scalarVersion, $value) === $value;
    }

    private function renderGraphNode(YamlNode $node, int $depth, string $path, bool $flowContext = false): string
    {
        if ($depth > $this->config->maxDepth) {
            throw new YamlDumperException("Maximum dumping depth of {$this->config->maxDepth} exceeded at {$path}.");
        }

        if ($node instanceof AliasNode) {
            if (!isset($this->graphAnchors[$node->name])) {
                throw new YamlDumperException("Alias *{$node->name} has no preceding anchor at {$path}.");
            }

            return '*' . $this->graphAnchors[$node->name];
        }

        $anchorName = null;
        if ($node->anchor() !== null) {
            $anchorName = $this->registerGraphAnchor($node->anchor());
        }
        $prefix = $this->renderNodeProperties($node, $anchorName);
        if ($node instanceof ScalarNode) {
            if (is_string($node->value)
                && preg_match('//u', $node->value) !== 1
                && $node->tag() === null
            ) {
                $prefix = '!!binary ' . $prefix;
            }

            return $prefix . $this->renderGraphScalar($node, $depth, $path, $flowContext);
        }

        if (!$node instanceof SequenceNode && !$node instanceof MappingNode) {
            throw new YamlDumperException('Unsupported node type ' . get_debug_type($node) . " at {$path}.");
        }

        $style = $this->resolveCollectionStyle($node, $flowContext, $path);
        if ($style === Style::FLOW) {
            return $prefix . ($node instanceof SequenceNode
                ? $this->renderGraphFlowSequence($node, $depth, $path)
                : $this->renderGraphFlowMapping($node, $depth, $path));
        }

        $body = $node instanceof SequenceNode
            ? $this->renderGraphBlockSequence($node, $depth, $path)
            : $this->renderGraphBlockMapping($node, $depth, $path);

        return $prefix === '' ? $body : rtrim($prefix, self::TRIM_CHARACTERS) . "\n" . $body;
    }

    private function renderNodeProperties(YamlNode $node, ?string $anchorName): string
    {
        $properties = [];
        if ($node->tag() !== null) {
            $properties[] = NodeProperties::renderTag($node->tag());
        }
        if ($anchorName !== null) {
            NodeProperties::validateAnchor($anchorName);
            $properties[] = '&' . $anchorName;
        }

        return $properties === [] ? '' : implode(' ', $properties) . ' ';
    }

    private function resetGraphAnchors(): void
    {
        $this->graphAnchors = [];
        $this->usedGraphAnchorNames = [];
        $this->nextGraphAnchor = 1;
    }

    private function registerGraphAnchor(string $anchorName): string
    {
        $emittedName = $anchorName;
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $anchorName) !== 1
            || isset($this->usedGraphAnchorNames[$anchorName])
        ) {
            do {
                $emittedName = 'yaml' . $this->nextGraphAnchor++;
            } while (isset($this->usedGraphAnchorNames[$emittedName]));
        }

        $this->graphAnchors[$anchorName] = $emittedName;
        $this->usedGraphAnchorNames[$emittedName] = true;

        return $emittedName;
    }

    private function renderGraphScalar(ScalarNode $node, int $depth, string $path, bool $flowContext): string
    {
        if (!is_string($node->value)) {
            if ($node->style !== Style::AUTO && $node->style !== Style::PLAIN) {
                throw new YamlDumperException("Quoted scalar style requires a string value at {$path}.");
            }

            return $this->renderScalar($node->value, $path);
        }

        if (preg_match('//u', $node->value) !== 1) {
            if ($node->style !== Style::AUTO && $node->style !== Style::PLAIN) {
                throw new YamlDumperException("Binary scalar values require plain style at {$path}.");
            }
            if ($node->tag() !== null && !$this->isBinaryTag($node->tag())) {
                throw new YamlDumperException("Non-UTF-8 strings require the !!binary tag at {$path}.");
            }

            return $this->renderBinaryString($node->value);
        }

        return match ($node->style) {
            Style::AUTO => $this->renderString($node->value, $path, $flowContext),
            Style::PLAIN => $this->renderExplicitPlainString($node->value, $path, $flowContext),
            Style::SINGLE => $this->renderSingleQuotedString($node->value, $path),
            Style::DOUBLE => $this->renderDoubleQuotedString($node->value, $path),
            Style::LITERAL => $this->renderBlockScalar($node->value, $depth, $path, $node->chomping, false, $flowContext),
            Style::FOLDED => $this->renderBlockScalar($node->value, $depth, $path, $node->chomping, true, $flowContext),
        };
    }

    private function renderBlockScalar(
        string $value,
        int $depth,
        string $path,
        string $chomping,
        bool $folded,
        bool $flowContext,
    ): string {
        if ($flowContext) {
            throw new YamlDumperException("A block scalar cannot be used in a flow context at {$path}.");
        }

        $value = $this->validateString($value, $path);
        if (str_contains($value, "\r")) {
            throw new YamlDumperException("Block scalars cannot preserve carriage returns at {$path}.");
        }

        $trailingNewlines = strlen($value) - strlen(rtrim($value, "\n"));
        $content = rtrim($value, "\n");
        $effectiveChomping = $chomping === Chomping::AUTO
            ? match (true) {
                $content === '' && $trailingNewlines > 0 => Chomping::KEEP,
                $trailingNewlines === 0 => Chomping::STRIP,
                $trailingNewlines === 1 => Chomping::CLIP,
                default => Chomping::KEEP,
            }
        : $chomping;
        if (($effectiveChomping === Chomping::STRIP && $trailingNewlines !== 0)
            || ($effectiveChomping === Chomping::CLIP && ($trailingNewlines !== 1 || $content === ''))
            || ($effectiveChomping === Chomping::KEEP
                && ($content === '' ? $trailingNewlines < 1 : $trailingNewlines < 2))
        ) {
            throw new YamlDumperException("The selected chomping mode cannot preserve the scalar value at {$path}.");
        }

        $lines = $content === '' ? ($value === '' ? [] : ['']) : explode("\n", $content);
        $firstContentLine = null;
        foreach ($lines as $line) {
            if ($line !== '') {
                $firstContentLine = $line;
                break;
            }
        }
        $needsIndentIndicator = is_string($firstContentLine) && str_starts_with($firstContentLine, ' ');
        if ($needsIndentIndicator && $this->config->indent > 9) {
            throw new YamlDumperException("Block scalar indentation exceeds YAML's indicator range at {$path}.");
        }
        if ($folded) {
            $lines = $this->encodeFoldedScalarLines($lines);
        }

        $body = implode("\n", $lines);
        if ($effectiveChomping === Chomping::KEEP) {
            $body .= str_repeat("\n", $trailingNewlines - 1);
        }

        $indicator = $folded ? '>' : '|';
        if ($needsIndentIndicator) {
            $indicator .= $this->config->indent;
        }
        $indicator .= match ($effectiveChomping) {
            Chomping::STRIP => '-',
            Chomping::KEEP => '+',
            default => '',
        };
        if ($lines !== []) {
            $indent = str_repeat(' ', max(1, $depth) * $this->config->indent);
            $body = "\n" . $indent . str_replace("\n", "\n" . $indent, $body);
        }

        return $indicator . $body;
    }

    /**
     * Add the blank physical lines needed for YAML folding to reproduce the
     * requested newlines, accounting for more-indented content lines.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function encodeFoldedScalarLines(array $lines): array
    {
        $encoded = [];
        $previousContentLine = null;
        $blankLineCount = 0;

        foreach ($lines as $line) {
            if ($line === '') {
                $blankLineCount++;

                continue;
            }

            if ($previousContentLine === null) {
                for ($index = 0; $index < $blankLineCount; $index++) {
                    $encoded[] = '';
                }
            } else {
                $breakCount = $blankLineCount + 1;
                $bothRegular = !$this->isMoreIndentedBlockLine($previousContentLine)
                    && !$this->isMoreIndentedBlockLine($line);
                $physicalBlankLineCount = $bothRegular ? $breakCount : $blankLineCount;
                for ($index = 0; $index < $physicalBlankLineCount; $index++) {
                    $encoded[] = '';
                }
            }

            $encoded[] = $line;
            $previousContentLine = $line;
            $blankLineCount = 0;
        }

        if ($previousContentLine === null) {
            return array_fill(0, $blankLineCount, '');
        }

        return $encoded;
    }

    private function isMoreIndentedBlockLine(string $line): bool
    {
        return $line !== '' && ($line[0] === ' ' || $line[0] === "\t");
    }

    private function renderSingleQuotedString(string $value, string $path): string
    {
        $value = $this->validateString($value, $path);
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]|[\x{0080}-\x{009F}\x{2028}\x{2029}]/u', $value) === 1) {
            return $this->renderValidatedDoubleQuotedString($value, $path);
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function renderExplicitPlainString(string $value, string $path, bool $flowContext): string
    {
        $value = $this->validateString($value, $path);
        if (!$this->isPlainStringSafe($value, $flowContext)) {
            throw new YamlDumperException("String cannot be emitted as a plain scalar at {$path}.");
        }

        return $value;
    }

    private function renderDoubleQuotedString(string $value, string $path): string
    {
        $value = $this->validateString($value, $path);

        return $this->renderValidatedDoubleQuotedString($value, $path);
    }

    private function renderValidatedDoubleQuotedString(string $value, string $path): string
    {
        $quoted = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!is_string($quoted)) {
            throw new YamlDumperException("Unable to encode string at {$path}.");
        }

        $quoted = preg_replace_callback(
            '/[\x{0080}-\x{0084}\x{0086}-\x{009F}]/u',
            static fn (array $match): string => sprintf('\\x%02X', ord($match[0][1])),
            $quoted,
        ) ?? throw new YamlDumperException("Unable to escape string at {$path}.");

        return str_replace(
            ["\xC2\x85", "\xE2\x80\xA8", "\xE2\x80\xA9", '\\u2028', '\\u2029'],
            ['\\N', '\\L', '\\P', '\\L', '\\P'],
            $quoted,
        );
    }

    private function validateString(string $value, string $path): string
    {
        if (preg_match('//u', $value) !== 1) {
            throw new YamlDumperException("String is not valid UTF-8 at {$path}.");
        }
        if (preg_match('/[\x{FFFE}\x{FFFF}]/u', $value) === 1) {
            throw new YamlDumperException("String contains a character that YAML cannot represent at {$path}.");
        }

        return $value;
    }

    private function renderBinaryString(string $value): string
    {
        $encoded = base64_encode($value);

        return $encoded === '' ? "''" : $encoded;
    }

    private function isBinaryTag(?string $tag): bool
    {
        return $tag === '!!binary' || $tag === '!<tag:yaml.org,2002:binary>';
    }

    private function resolveCollectionStyle(SequenceNode|MappingNode $node, bool $flowContext, string $path): string
    {
        if ($flowContext && $node->style === Style::BLOCK) {
            throw new YamlDumperException("A block collection cannot be used in a flow context at {$path}.");
        }

        if ($flowContext || $node->style === Style::FLOW || ($node->style === Style::AUTO && $this->config->flowCollections)) {
            return Style::FLOW;
        }

        if ($node->style === Style::BLOCK || $node->style === Style::AUTO) {
            return Style::BLOCK;
        }

        throw new YamlDumperException("Unsupported collection style at {$path}.");
    }

    private function renderGraphFlowSequence(SequenceNode $node, int $depth, string $path): string
    {
        $items = [];
        foreach ($node->items as $index => $item) {
            $items[] = $this->renderGraphNode($item, $depth + 1, "{$path}[{$index}]", true);
        }

        return '[' . implode(', ', $items) . ']';
    }

    private function renderGraphFlowMapping(MappingNode $node, int $depth, string $path): string
    {
        $pairs = [];
        foreach ($node->pairs as $index => [$key, $value]) {
            $keyText = $this->renderGraphMappingKey($key, $depth + 1, "{$path}.key{$index}", true);
            if ($key instanceof AliasNode) {
                $keyText .= ' ';
            }
            $valueText = $this->renderGraphNode($value, $depth + 1, "{$path}.value{$index}", true);
            $pairs[] = $keyText . ': ' . $valueText;
        }

        return '{' . implode(', ', $pairs) . '}';
    }

    private function renderGraphBlockSequence(SequenceNode $node, int $depth, string $path): string
    {
        if ($node->items === []) {
            return str_repeat(' ', $depth * $this->config->indent) . '[]';
        }

        $lines = [];
        $indent = str_repeat(' ', $depth * $this->config->indent);
        foreach ($node->items as $index => $item) {
            $itemPath = "{$path}[{$index}]";
            $rendered = $this->renderGraphNode($item, $depth + 1, $itemPath);
            if ($this->isGraphBlockCollection($item)) {
                $lines[] = $indent . '-' . $this->graphCollectionHead($rendered, $item);
                $body = $this->graphCollectionBody($rendered, $item);
                if ($body !== '') {
                    $lines[] = $body;
                }
            } else {
                $lines[] = $indent . '- ' . $rendered;
            }
        }

        return implode("\n", $lines);
    }

    private function renderGraphBlockMapping(MappingNode $node, int $depth, string $path): string
    {
        if ($node->pairs === []) {
            return str_repeat(' ', $depth * $this->config->indent) . '{}';
        }

        if ($node->style === Style::AUTO
            && $this->hasComplexGraphKeyAfterFirstPair($node)
            && $this->canRenderGraphMappingAsFlow($node)
        ) {
            return $this->renderGraphFlowMapping($node, $depth, $path);
        }

        $lines = [];
        $indent = str_repeat(' ', $depth * $this->config->indent);
        foreach ($node->pairs as $index => [$key, $value]) {
            $keyPath = "{$path}.key{$index}";
            $valuePath = "{$path}.value{$index}";
            $keyText = $this->renderGraphMappingKey($key, $depth + 1, $keyPath, true);
            $renderedValue = $this->renderGraphNode($value, $depth + 1, $valuePath);
            if ($key instanceof SequenceNode || $key instanceof MappingNode) {
                $lines[] = $indent . '? ' . $keyText;
                if ($this->isGraphBlockCollection($value)) {
                    $lines[] = $indent . ':' . $this->graphCollectionHead($renderedValue, $value);
                    $body = $this->graphCollectionBody($renderedValue, $value);
                    if ($body !== '') {
                        $lines[] = $body;
                    }
                } else {
                    $lines[] = $indent . ': ' . $renderedValue;
                }

                continue;
            }
            if ($this->isGraphBlockCollection($value)) {
                $lines[] = $indent . $keyText . ':' . $this->graphCollectionHead($renderedValue, $value);
                $body = $this->graphCollectionBody($renderedValue, $value);
                if ($body !== '') {
                    $lines[] = $body;
                }
            } else {
                $lines[] = $indent . $keyText . ': ' . $renderedValue;
            }
        }

        return implode("\n", $lines);
    }

    private function hasComplexGraphKeyAfterFirstPair(MappingNode $node): bool
    {
        foreach (array_slice($node->pairs, 1) as [$key]) {
            if ($key instanceof SequenceNode || $key instanceof MappingNode) {
                return true;
            }
        }

        return false;
    }

    private function canRenderGraphMappingAsFlow(MappingNode $node): bool
    {
        foreach ($node->pairs as [$key, $value]) {
            if (!$this->canRenderGraphNodeInFlow($key) || !$this->canRenderGraphNodeInFlow($value)) {
                return false;
            }
        }

        return true;
    }

    private function canRenderGraphNodeInFlow(YamlNode $node): bool
    {
        if ($node instanceof AliasNode) {
            return true;
        }
        if ($node instanceof ScalarNode) {
            return !in_array($node->style, Style::BLOCK_SCALAR, true);
        }
        if ($node->style === Style::BLOCK) {
            return false;
        }
        if ($node instanceof SequenceNode) {
            foreach ($node->items as $item) {
                if (!$this->canRenderGraphNodeInFlow($item)) {
                    return false;
                }
            }
        } else {
            foreach ($node->pairs as [$key, $value]) {
                if (!$this->canRenderGraphNodeInFlow($key) || !$this->canRenderGraphNodeInFlow($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function renderGraphMappingKey(YamlNode $key, int $depth, string $path, bool $flowContext): string
    {
        if ($key instanceof ScalarNode && $key->value === '<<' && $key->tag() === '!!merge'
            && $key->anchor() === null
        ) {
            return '<<';
        }

        return $this->renderGraphNode($key, $depth, $path, $flowContext);
    }

    private function isGraphBlockCollection(YamlNode $node): bool
    {
        if (!$node instanceof SequenceNode && !$node instanceof MappingNode) {
            return false;
        }

        return $node->style === Style::BLOCK || ($node->style === Style::AUTO && !$this->config->flowCollections);
    }

    private function graphCollectionHead(string $rendered, SequenceNode|MappingNode $node): string
    {
        if ($node->tag() === null && $node->anchor() === null) {
            return '';
        }

        $newline = strpos($rendered, "\n");

        return ' ' . trim($newline === false ? $rendered : substr($rendered, 0, $newline), self::TRIM_CHARACTERS);
    }

    private function graphCollectionBody(string $rendered, SequenceNode|MappingNode $node): string
    {
        if ($node->tag() === null && $node->anchor() === null) {
            return $rendered;
        }

        $newline = strpos($rendered, "\n");

        return $newline === false ? '' : substr($rendered, $newline + 1);
    }

    private function isMultilineCollection(mixed $value): bool
    {
        if ($this->config->flowCollections) {
            return false;
        }

        if ($value instanceof \stdClass) {
            return get_object_vars($value) !== [];
        }
        if ($value instanceof \ArrayObject) {
            return $value->count() > 0;
        }
        if (!is_array($value) || $value === []) {
            return false;
        }

        return true;
    }

    private function childPath(string $path, int|string $key): string
    {
        return is_int($key) ? "{$path}[{$key}]" : "{$path}." . $key;
    }
}
