<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use MaxBeckers\YamlParser\Tests\Support\YamlTestSuiteEventAdapter;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YamlTestSuiteEventAdapterTest extends TestCase
{
    public function testBuildsOrderedNodesAndRetainsDocumentBoundaries(): void
    {
        $events = <<<'EVENTS'
+STR
+DOC ---
+MAP
=VAL :items
+SEQ [] &sequence
=VAL <tag:yaml.org,2002:str> :true
=VAL "line\nbreak
-SEQ
=VAL :alias
=ALI *sequence
-MAP
-DOC ...
+DOC
=VAL <tag:yaml.org,2002:int> :42
-DOC
-STR
EVENTS;

        $stream = (new YamlTestSuiteEventAdapter())->parse($events);

        self::assertCount(2, $stream->documents);
        $root = $stream->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('items', $root->pairs[0][0]->value);

        $sequence = $root->pairs[0][1];
        self::assertInstanceOf(SequenceNode::class, $sequence);
        self::assertSame(Style::FLOW, $sequence->style);
        self::assertSame('sequence', $sequence->anchor());
        self::assertSame('!!str', $sequence->items[0]->tag());
        self::assertSame('true', $sequence->items[0]->value);
        self::assertSame("line\nbreak", $sequence->items[1]->value);

        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertSame('sequence', $root->pairs[1][1]->name);
        self::assertSame(42, $stream->documents[1]->root->value);
        self::assertSame('!!int', $stream->documents[1]->root->tag());
    }

    public function testDumpsAndParsesAdaptedEventGraph(): void
    {
        $events = <<<'EVENTS'
+STR
+DOC ---
+MAP
=VAL :original
=VAL &anchor :value
=VAL :copy
=ALI *anchor
-MAP
-DOC
-STR
EVENTS;

        $yaml = (new YamlDumper())->dumpStream((new YamlTestSuiteEventAdapter())->parse($events));
        $parsed = (new YamlParser())->parseGraph($yaml);
        $mapping = $parsed->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $mapping);
        self::assertSame('anchor', $mapping->pairs[0][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $mapping->pairs[1][1]);
        self::assertSame('anchor', $mapping->pairs[1][1]->name);
    }

    public function testRejectsMalformedEventStreamsWithLineContext(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('line 3');

        (new YamlTestSuiteEventAdapter())->parse("+STR\n+DOC\n=ALI\n-DOC\n-STR");
    }

    public function testResolvesImplicitPlainScalarsButKeepsQuotedStrings(): void
    {
        $events = <<<'EVENTS'
+STR
+DOC
+SEQ
=VAL :true
=VAL "true
-SEQ
-DOC
-STR
EVENTS;
        $sequence = (new YamlTestSuiteEventAdapter())->parse($events)->documents[0]->root;

        self::assertInstanceOf(SequenceNode::class, $sequence);
        self::assertTrue($sequence->items[0]->value);
        self::assertSame('true', $sequence->items[1]->value);
        self::assertSame(Style::DOUBLE, $sequence->items[1]->style);
    }

    #[DataProvider('validYamlTestSuiteEventProvider')]
    public function testDumpsAndParsesValidYamlTestSuiteEventFixtures(string $fixture, string $eventFile): void
    {
        if ($eventFile === '') {
            $this->markTestSkipped('The YAML test suite is not available.');
        }

        $stream = (new YamlTestSuiteEventAdapter())->parse(file_get_contents($eventFile));
        $yaml = (new YamlDumper())->dumpStream($stream);
        $parsed = (new YamlParser())->parseGraph($yaml);

        if ($stream->documents === []) {
            self::assertSame('', $yaml, $fixture);
        } else {
            self::assertStringEndsWith("\n", $yaml, $fixture);
        }
        self::assertCount(count($stream->documents), $parsed->documents, $fixture);
    }

    public static function validYamlTestSuiteEventProvider(): \Generator
    {
        $suiteDir = dirname(__DIR__) . '/vendor/yaml/yaml-test-suite';
        if (!is_dir($suiteDir)) {
            yield 'suite-unavailable' => ['suite-unavailable', ''];

            return;
        }

        $eventFiles = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($suiteDir, \FilesystemIterator::SKIP_DOTS),
        );
        $fixtureCount = 0;
        foreach ($eventFiles as $eventFile) {
            if ($eventFile->getFilename() !== 'test.event'
                || is_file($eventFile->getPath() . DIRECTORY_SEPARATOR . 'error')
            ) {
                continue;
            }

            $fixture = substr($eventFile->getPath(), strlen($suiteDir) + 1);
            ++$fixtureCount;
            yield $fixture => [$fixture, $eventFile->getPathname()];
        }

        if ($fixtureCount === 0) {
            yield 'suite-has-no-event-fixtures' => ['suite-has-no-event-fixtures', ''];
        }
    }
}
