<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\Tests\Support\ValueGraphComparison;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YamlValueRoundTripTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validYamlTestSuiteValueProvider(): iterable
    {
        $suiteDir = dirname(__DIR__) . '/vendor/yaml/yaml-test-suite';
        if (!is_dir($suiteDir)) {
            yield 'suite-unavailable' => ['suite-unavailable', ''];

            return;
        }

        $fixtures = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($suiteDir, \FilesystemIterator::SKIP_DOTS),
        );
        $fixtureCount = 0;
        foreach ($fixtures as $fixture) {
            if ($fixture->getFilename() !== 'test.event'
                || is_file($fixture->getPath() . DIRECTORY_SEPARATOR . 'error')
            ) {
                continue;
            }

            $input = $fixture->getPath() . DIRECTORY_SEPARATOR . 'in.yaml';
            if (!is_file($input)) {
                continue;
            }

            $name = substr($fixture->getPath(), strlen($suiteDir) + 1);
            ++$fixtureCount;
            yield $name => [$name, $input];
        }

        if ($fixtureCount === 0) {
            yield 'suite-has-no-valid-fixtures' => ['suite-has-no-valid-fixtures', ''];
        }
    }

    #[DataProvider('validYamlTestSuiteValueProvider')]
    public function testValidYamlTestSuiteFixturesRoundTripInBothValueModes(string $fixture, string $inputPath): void
    {
        if ($inputPath === '') {
            self::markTestSkipped('The YAML test suite is not available: ' . $fixture);
        }

        $input = file_get_contents($inputPath);
        self::assertNotFalse($input, "Unable to read YAML test-suite fixture {$fixture}.");

        foreach ([false, true] as $plainArrays) {
            $mode = $plainArrays ? 'plain-array' : 'object';
            $parser = new YamlParser(preferPlainArrays: $plainArrays);
            $original = $parser->parse($input, stripWrapperOnSingleItem: false);
            $yaml = (new YamlDumper())->dumpDocuments($original);
            $roundTrip = $parser->parse($yaml, stripWrapperOnSingleItem: false);

            $difference = (new ValueGraphComparison())->difference($original, $roundTrip);
            self::assertNull($difference, "{$fixture} ({$mode}): {$difference}");
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function objectGraphCases(): iterable
    {
        yield 'nested values' => ["name: Ada\ncount: 2\nflags: [true, false, null]\nnested: {key: value}\n"];
        yield 'shared collections' => ["first: &shared {name: service, ports: [80, 443]}\nsecond: *shared\n"];
        yield 'equal but distinct collections' => ["first: {name: service}\nsecond: {name: service}\n"];
        yield 'self cycle' => ["&root\nname: root\nself: *root\n"];
        yield 'mutual cycle with shared child' => ["&root\nchild: &child\n  parent: *root\n  self: *child\nother: *child\n"];
        yield 'non-finite and signed-zero scalars' => ["positive: .inf\nnegative: -.inf\nnot_a_number: .nan\nzero: -0.0\n"];
        yield 'separate documents' => ["---\nfirst: &shared {value: one}\nsecond: *shared\n---\nfirst: &shared {value: two}\nsecond: *shared\n"];
    }

    #[DataProvider('objectGraphCases')]
    public function testParserValueRoundTripPreservesCollectionIdentity(string $input): void
    {
        $parser = new YamlParser();
        $original = $parser->parse($input, stripWrapperOnSingleItem: false);
        $yaml = (new YamlDumper())->dumpDocuments($original);
        $roundTrip = $parser->parse($yaml, stripWrapperOnSingleItem: false);

        $this->assertSameValueGraph($original, $roundTrip, new \SplObjectStorage(), new \SplObjectStorage());
    }

    public function testPlainArrayRoundTripPreservesValuesWithoutAssumingAliasIdentity(): void
    {
        $input = "---\nfirst: &shared {name: service, ports: [80, 443]}\nsecond: *shared\n---\nitems: [true, 2, null]\n";
        $parser = new YamlParser(preferPlainArrays: true);
        $original = $parser->parse($input, stripWrapperOnSingleItem: false);
        $yaml = (new YamlDumper())->dumpDocuments($original);
        $roundTrip = $parser->parse($yaml, stripWrapperOnSingleItem: false);

        self::assertSame($original, $roundTrip);
    }

    public function testPlainArrayRoundTripCoversMixedAndSparseKeysInBothStyles(): void
    {
        $input = <<<'YAML'
root:
  0: zero
  2: two
  label: text
sequence: [zero, two]
YAML;

        foreach ([false, true] as $flowCollections) {
            $parser = new YamlParser(preferPlainArrays: true);
            $original = $parser->parse($input);
            $yaml = (new YamlDumper(new \MaxBeckers\YamlParser\Config\DumpingConfig(
                flowCollections: $flowCollections,
            )))->dump($original);
            $roundTrip = $parser->parse($yaml);

            self::assertSame($original, $roundTrip);
            self::assertStringContainsString($flowCollections ? '{' : 'root:', $yaml);
        }
    }

    public function testResolvedMergeValueDumpEmitsExpandedEntriesInsteadOfInventingMergeSyntax(): void
    {
        $input = <<<'YAML'
base: &base {nested: {keep: yes}, scalar: old}
merged: {<<: *base, scalar: new}
YAML;
        $parser = new YamlParser(preferPlainArrays: true);
        $original = $parser->parse($input);
        $yaml = (new YamlDumper())->dump($original);

        self::assertStringNotContainsString('<<', $yaml);
        self::assertStringContainsString("merged:\n  nested:\n    keep: yes\n  scalar: new\n", $yaml);
        self::assertSame($original, $parser->parse($yaml));
    }

    public function testResolvedMergeRoundTripPreservesPrecedenceNullsAndLiteralMergeKeys(): void
    {
        $input = <<<'YAML'
first: &first {priority: first, inherited: one, nullValue: null, nested: {enabled: true}}
second: &second {priority: second, fallback: second, nullValue: fallback}
empty: &empty {}
before: {priority: explicit, nullValue: null, <<: [*empty, *first, *second]}
after: {<<: [*first, *second], priority: explicit, nullValue: null}
mergedSources: {<<: [*first, *second]}
literal: {"<<": literal}
YAML;

        foreach ([false, true] as $plainArrays) {
            $parser = new YamlParser(preferPlainArrays: $plainArrays);
            $original = $parser->parse($input);
            $yaml = (new YamlDumper())->dump($original);
            $roundTrip = $parser->parse($yaml);

            self::assertSame('explicit', $original['before']['priority']);
            self::assertNull($original['before']['nullValue']);
            self::assertSame('one', $original['before']['inherited']);
            self::assertSame('explicit', $original['after']['priority']);
            self::assertNull($original['after']['nullValue']);
            self::assertSame('first', $original['mergedSources']['priority']);
            self::assertNull($original['mergedSources']['nullValue']);
            self::assertSame('literal', $original['literal']['<<']);
            self::assertStringContainsString("'<<': literal", $yaml);
            self::assertStringNotContainsString('<<: [', $yaml);
            self::assertNull((new ValueGraphComparison())->difference($original, $roundTrip));
        }
    }

    public function testMetadataRoundTripPreservesAmbiguousKindsInBothValueModes(): void
    {
        $input = "empty_map: {}\nempty_list: []\nnumeric: {0: item}\nparent:\n  'key.with.dots': {}\n";
        foreach ([false, true] as $plainArrays) {
            $config = new ParsingConfig(returnPlainArrays: $plainArrays, preserveMetadata: true);
            $parser = new YamlParser(config: $config);
            $original = $parser->parse($input);
            $yaml = (new YamlDumper())->dumpWithMetadata($original, $parser->getMetadataProvider());
            $reparser = new YamlParser(config: $config);
            $roundTrip = $reparser->parse($yaml);
            $this->assertSameValueGraph($original, $roundTrip, new \SplObjectStorage(), new \SplObjectStorage());

            $metadata = $reparser->getMetadataProvider();
            self::assertSame('mapping', $metadata->getNodeKind(['empty_map']));
            self::assertSame('sequence', $metadata->getNodeKind(['empty_list']));
            self::assertSame('mapping', $metadata->getNodeKind(['numeric']));
            self::assertSame('mapping', $metadata->getNodeKind(['parent', 'key.with.dots']));
        }
    }

    /**
     * @param \SplObjectStorage<object, object> $forward
     * @param \SplObjectStorage<object, object> $reverse
     */
    private function assertSameValueGraph(mixed $expected, mixed $actual, \SplObjectStorage $forward, \SplObjectStorage $reverse): void
    {
        if ($expected instanceof \ArrayObject) {
            self::assertInstanceOf(\ArrayObject::class, $actual);
            if ($forward->offsetExists($expected)) {
                self::assertSame($forward[$expected], $actual);

                return;
            }
            self::assertFalse($reverse->offsetExists($actual), 'Distinct collections must remain distinct.');
            $forward[$expected] = $actual;
            $reverse[$actual] = $expected;
            $expected = $expected->getArrayCopy();
            $actual = $actual->getArrayCopy();
        }

        if (is_array($expected)) {
            self::assertIsArray($actual);
            self::assertSame(array_keys($expected), array_keys($actual));
            foreach ($expected as $key => $value) {
                $this->assertSameValueGraph($value, $actual[$key], $forward, $reverse);
            }

            return;
        }

        if (is_float($expected) && is_nan($expected)) {
            self::assertIsFloat($actual);
            self::assertNan($actual);

            return;
        }
        if (is_float($expected) && $expected === 0.0) {
            self::assertIsFloat($actual);
            self::assertSame(fdiv(1.0, $expected), fdiv(1.0, $actual));
        }
        self::assertSame($expected, $actual);
    }
}
