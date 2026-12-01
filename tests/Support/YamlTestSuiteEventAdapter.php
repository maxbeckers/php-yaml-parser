<?php

namespace MaxBeckers\YamlParser\Tests\Support;

use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\DocumentNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use MaxBeckers\YamlParser\Node\StreamNode;
use MaxBeckers\YamlParser\Node\YamlNode;
use MaxBeckers\YamlParser\Parser\FastScalarResolver;
use MaxBeckers\YamlParser\Format\Version;

final class YamlTestSuiteEventAdapter
{
    /** @var list<array{kind: 'mapping'|'sequence', tag: ?string, anchor: ?string, style: string, children: list<mixed>}> */
    private array $frames = [];
    /** @var list<DocumentNode> */
    private array $documents = [];
    private ?YamlNode $documentRoot = null;
    private bool $documentOpen = false;
    private bool $streamOpen = false;
    private bool $streamClosed = false;

    public function parse(string $events): StreamNode
    {
        $this->reset();
        $lines = preg_split('/\r\n|\n|\r/', $events);
        if ($lines === false) {
            throw new \UnexpectedValueException('Unable to split YAML test-suite events.');
        }

        foreach ($lines as $index => $line) {
            if ($line === '') {
                continue;
            }

            try {
                $this->consume($line);
            } catch (\Throwable $exception) {
                throw new \UnexpectedValueException(
                    sprintf('Invalid YAML test-suite event on line %d: %s', $index + 1, $exception->getMessage()),
                    previous: $exception,
                );
            }
        }

        if (!$this->streamOpen || !$this->streamClosed || $this->documentOpen || $this->frames !== []) {
            throw new \UnexpectedValueException('YAML test-suite event stream ended before all containers were closed.');
        }

        return new StreamNode($this->documents);
    }

    private function reset(): void
    {
        $this->frames = [];
        $this->documents = [];
        $this->documentRoot = null;
        $this->documentOpen = false;
        $this->streamOpen = false;
        $this->streamClosed = false;
    }

    private function consume(string $line): void
    {
        if ($line === '+STR') {
            if ($this->streamOpen || $this->streamClosed) {
                throw new \UnexpectedValueException('Stream start is duplicated or out of order.');
            }
            $this->streamOpen = true;

            return;
        }
        if ($line === '-STR') {
            if (!$this->streamOpen || $this->documentOpen || $this->frames !== []) {
                throw new \UnexpectedValueException('Stream cannot end while a document is open.');
            }
            $this->streamClosed = true;

            return;
        }
        if (str_starts_with($line, '+DOC')) {
            $this->startDocument(substr($line, 4));

            return;
        }
        if ($line === '-DOC' || $line === '-DOC ...') {
            $this->finishDocument();

            return;
        }
        if (str_starts_with($line, '+MAP')) {
            $this->startCollection('mapping', substr($line, 4));

            return;
        }
        if (str_starts_with($line, '+SEQ')) {
            $this->startCollection('sequence', substr($line, 4));

            return;
        }
        if ($line === '-MAP') {
            $this->finishCollection('mapping');

            return;
        }
        if ($line === '-SEQ') {
            $this->finishCollection('sequence');

            return;
        }
        if (str_starts_with($line, '=VAL')) {
            $this->append($this->parseScalar(substr($line, 4)));

            return;
        }
        if (str_starts_with($line, '=ALI')) {
            $alias = trim(substr($line, 4));
            if (!str_starts_with($alias, '*') || strlen($alias) === 1) {
                throw new \UnexpectedValueException('Alias events must contain a named alias.');
            }
            $this->append(new AliasNode(substr($alias, 1)));

            return;
        }

        throw new \UnexpectedValueException('Unknown event token.');
    }

    private function startDocument(string $properties): void
    {
        if (!$this->streamOpen || $this->streamClosed || $this->documentOpen || trim($properties) !== ''
            && trim($properties) !== '---'
        ) {
            throw new \UnexpectedValueException('Document start is duplicated, malformed, or out of order.');
        }

        $this->documentOpen = true;
        $this->documentRoot = null;
    }

    private function finishDocument(): void
    {
        if (!$this->documentOpen || $this->frames !== []) {
            throw new \UnexpectedValueException('Document cannot end before its collections are closed.');
        }
        $this->documents[] = new DocumentNode($this->documentRoot ?? new ScalarNode(null));
        $this->documentOpen = false;
        $this->documentRoot = null;
    }

    private function startCollection(string $kind, string $properties): void
    {
        $this->assertDocumentOpen();
        [$tag, $anchor, $style, $remaining] = $this->parseProperties(trim($properties));
        if ($remaining !== '') {
            throw new \UnexpectedValueException('Unexpected collection event properties.');
        }

        $this->frames[] = [
            'kind' => $kind,
            'tag' => $tag,
            'anchor' => $anchor,
            'style' => $style,
            'children' => [],
        ];
    }

    private function finishCollection(string $kind): void
    {
        $frame = array_pop($this->frames);
        if ($frame === null || $frame['kind'] !== $kind) {
            throw new \UnexpectedValueException('Collection end token does not match the open collection.');
        }

        if ($kind === 'sequence') {
            $node = new SequenceNode($frame['children'], $frame['tag'], $frame['anchor'], $frame['style']);
        } else {
            if (count($frame['children']) % 2 !== 0) {
                throw new \UnexpectedValueException('Mapping event contains a key without a value.');
            }
            $pairs = [];
            foreach (array_chunk($frame['children'], 2) as [$key, $value]) {
                $pairs[] = [$key, $value];
            }
            $node = new MappingNode($pairs, $frame['tag'], $frame['anchor'], $frame['style']);
        }

        $this->append($node);
    }

    private function append(YamlNode $node): void
    {
        $this->assertDocumentOpen();
        if ($this->frames === []) {
            if ($this->documentRoot !== null) {
                throw new \UnexpectedValueException('Document contains multiple root nodes.');
            }
            $this->documentRoot = $node;

            return;
        }

        $index = array_key_last($this->frames);
        $this->frames[$index]['children'][] = $node;
    }

    private function parseScalar(string $properties): ScalarNode
    {
        [$tag, $anchor, $style, $content] = $this->parseProperties(ltrim($properties));
        if ($content === '') {
            throw new \UnexpectedValueException('Scalar event is missing its style marker.');
        }

        $styleMarker = $content[0];
        $style = match ($styleMarker) {
            ':' => Style::PLAIN,
            "'" => Style::SINGLE,
            '"' => Style::DOUBLE,
            '|' => Style::AUTO,
            '>' => Style::AUTO,
            default => throw new \UnexpectedValueException('Scalar event has an unknown style marker.'),
        };
        $value = $this->decodeScalarContent(substr($content, 1));
        if ($tag === null && $style === Style::PLAIN) {
            if ($value === '') {
                return new ScalarNode(null, nodeAnchor: $anchor, sourceValue: '');
            }
            $resolved = FastScalarResolver::resolve(Version::VERSION_1_2, $value);
            if ($resolved !== $value) {
                return new ScalarNode($resolved, nodeAnchor: $anchor, sourceValue: $value);
            }
        }

        if ($tag !== null && str_starts_with($tag, '!!')) {
            $resolved = $this->resolveTaggedScalar(substr($tag, 2), $value);
            if ($resolved !== $value) {
                return new ScalarNode($resolved, $tag, $anchor, sourceValue: $value);
            }
        }

        $nodeStyle = $style === Style::PLAIN ? Style::AUTO : $style;

        return new ScalarNode($value, $tag, $anchor, $nodeStyle, $value);
    }

    /**
     * @return array{?string, ?string, string, string}
     */
    private function parseProperties(string $properties): array
    {
        $tag = null;
        $anchor = null;
        $offset = 0;
        $style = Style::AUTO;
        while (preg_match('/\G\s*(<[^>]*>|&[^\s]+|\[\]|\{\})(?=\s|$)/', $properties, $matches, 0, $offset) === 1) {
            $property = $matches[1];
            if ($property === '[]' || $property === '{}') {
                if ($style === Style::FLOW) {
                    throw new \UnexpectedValueException('Node has multiple collection-style properties.');
                }
                $style = Style::FLOW;
            } elseif ($property[0] === '<') {
                if ($tag !== null) {
                    throw new \UnexpectedValueException('Node has multiple tag properties.');
                }
                $tag = $this->normalizeTag(substr($property, 1, -1));
            } else {
                if ($anchor !== null) {
                    throw new \UnexpectedValueException('Node has multiple anchor properties.');
                }
                $anchor = substr($property, 1);
            }
            $offset += strlen($matches[0]);
        }

        $remaining = ltrim(substr($properties, $offset));

        return [$tag, $anchor, $style, $remaining];
    }

    private function normalizeTag(string $tag): string
    {
        if (str_starts_with($tag, 'tag:yaml.org,2002:')) {
            return '!!' . substr($tag, strlen('tag:yaml.org,2002:'));
        }
        if ($tag === '!' || str_starts_with($tag, '!')) {
            return $tag;
        }

        return '!<' . $tag . '>';
    }

    private function decodeScalarContent(string $value): string
    {
        $decoded = '';
        for ($index = 0, $length = strlen($value); $index < $length; ++$index) {
            if ($value[$index] !== '\\') {
                $decoded .= $value[$index];
                continue;
            }
            if (++$index >= $length) {
                throw new \UnexpectedValueException('Scalar content ends with an incomplete escape.');
            }

            $decoded .= match ($value[$index]) {
                '\\' => '\\',
                '0' => "\0",
                'a' => "\x07",
                'b' => "\x08",
                't' => "\t",
                'n' => "\n",
                'v' => "\x0B",
                'f' => "\x0C",
                'r' => "\r",
                'e' => "\x1B",
                ' ' => "\xC2\xA0",
                'N' => "\xC2\x85",
                '_' => "\xC2\xA0",
                'L' => "\xE2\x80\xA8",
                'P' => "\xE2\x80\xA9",
                default => throw new \UnexpectedValueException('Scalar content contains an unsupported escape.'),
            };
        }

        return $decoded;
    }

    private function resolveTaggedScalar(string $tag, string $value): mixed
    {
        return match ($tag) {
            'str' => $value,
            'null' => null,
            'bool' => in_array(strtolower($value), ['true', 'false'], true) ? strtolower($value) === 'true' : $value,
            'int' => FastScalarResolver::resolve(Version::VERSION_1_2, $value),
            'float' => $this->resolveTaggedFloat($value),
            default => $value,
        };
    }

    private function resolveTaggedFloat(string $value): mixed
    {
        $resolved = FastScalarResolver::resolve(Version::VERSION_1_2, $value);

        return is_int($resolved) ? (float) $resolved : $resolved;
    }

    private function assertDocumentOpen(): void
    {
        if (!$this->streamOpen || $this->streamClosed || !$this->documentOpen) {
            throw new \UnexpectedValueException('Node event appears outside a document.');
        }
    }
}
