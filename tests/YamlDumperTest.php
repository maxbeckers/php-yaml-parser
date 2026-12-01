<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Config\DumpingConfig;
use MaxBeckers\YamlParser\Config\DumpingConfigBuilder;
use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\Exception\ResolverException;
use MaxBeckers\YamlParser\Exception\YamlDumperException;
use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Format\Version;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\DocumentNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use MaxBeckers\YamlParser\Node\StreamNode;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\TestCase;

final class YamlDumperTest extends TestCase
{
    public function testDumpsAndParsesNestedValue(): void
    {
        $value = [
            'service' => 'api',
            'enabled' => true,
            'ports' => [8080, 8081],
            'metadata' => ['owner' => 'platform'],
        ];

        $yaml = (new YamlDumper())->dump($value);

        self::assertSame(
            "service: api\nenabled: true\nports:\n  - 8080\n  - 8081\nmetadata:\n  owner: platform\n",
            $yaml,
        );
        self::assertSame($value, (new YamlParser(preferPlainArrays: true))->parse($yaml));
    }

    public function testQuotesStringsThatWouldResolveAsOtherScalarTypes(): void
    {
        $yaml = (new YamlDumper())->dump([
            'boolean' => 'true',
            'null' => 'null',
            'number' => '12',
            'comment' => 'text # literal',
            'colon' => 'key: value',
            'quote' => "it's",
        ]);

        self::assertSame(
            "boolean: 'true'\n'null': 'null'\nnumber: '12'\ncomment: 'text # literal'\ncolon: 'key: value'\nquote: it's\n",
            $yaml,
        );

        $parsed = (new YamlParser(preferPlainArrays: true))->parse($yaml);
        self::assertSame('true', $parsed['boolean']);
        self::assertSame('null', $parsed['null']);
        self::assertSame('12', $parsed['number']);
        self::assertSame('text # literal', $parsed['comment']);
        self::assertSame('key: value', $parsed['colon']);
        self::assertSame("it's", $parsed['quote']);
    }

    public function testEscapesMultilineStringsAndPreservesFloatTypes(): void
    {
        $value = [
            'text' => "first\nsecond",
            'unicode' => "café\u{0085}next\u{2028}line",
            'float' => 3.0,
            'negativeZero' => -0.0,
        ];
        $yaml = (new YamlDumper())->dump($value);

        self::assertSame(
            "text: \"first\\nsecond\"\nunicode: \"café\\Nnext\\Lline\"\nfloat: 3.0\nnegativeZero: -0.0\n",
            $yaml,
        );
        self::assertSame($value, (new YamlParser(preferPlainArrays: true))->parse($yaml));
    }

    public function testLiteralBlockScalarsPreserveContentAndChomping(): void
    {
        $cases = [
            ['first line', Chomping::STRIP, "|-\n  first line\n"],
            ["first line\nsecond line\n", Chomping::CLIP, "|\n  first line\n  second line\n"],
            ["first line\nsecond line\n\n", Chomping::KEEP, "|+\n  first line\n  second line\n  \n"],
            ["  indented\nplain\n", Chomping::CLIP, "|2\n    indented\n  plain\n"],
            ['', Chomping::AUTO, "|-\n"],
            ["\n", Chomping::AUTO, "|+\n  \n"],
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ($cases as [$value, $chomping, $expected]) {
            $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: Style::LITERAL, chomping: $chomping));

            self::assertSame($expected, $yaml);
            self::assertSame($value, $parser->parse($yaml));
        }
    }

    public function testFoldedBlockScalarsPreserveUnindentedLines(): void
    {
        $value = "first line\nsecond line\nthird line\n";
        $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: Style::FOLDED));

        self::assertSame(">\n  first line\n  \n  second line\n  \n  third line\n", $yaml);
        self::assertSame($value, (new YamlParser(preferPlainArrays: true))->parse($yaml));
    }

    public function testFoldedBlockScalarsPreserveBlankLinesAndChomping(): void
    {
        $cases = [
            ["first\n\nthird\n", ">\n  first\n  \n  \n  third\n"],
            ["first\n\n\nthird", ">-\n  first\n  \n  \n  \n  third\n"],
            ["\nfirst\n", ">\n  \n  first\n"],
            ["\n\n", ">+\n  \n  \n"],
            ['', ">-\n"],
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ($cases as [$value, $expected]) {
            $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: 'folded'));

            self::assertSame($expected, $yaml);
            self::assertSame($value, $parser->parse($yaml));
        }
    }

    public function testIndentsNestedBlockScalarsAtTheirCollectionDepth(): void
    {
        $yaml = (new YamlDumper())->dumpNode(new MappingNode([
            [new ScalarNode('outer'), new MappingNode([
                [new ScalarNode('text'), new ScalarNode("first\nsecond", style: 'literal')],
            ])],
        ]));

        self::assertSame("outer:\n  text: |-\n    first\n    second\n", $yaml);
        self::assertSame(
            ['outer' => ['text' => "first\nsecond"]],
            (new YamlParser(preferPlainArrays: true))->parse($yaml),
        );
    }

    public function testFoldedBlockScalarsPreserveMoreIndentedLines(): void
    {
        $cases = [
            ["first\n indented\nthird", ">-\n  first\n   indented\n  third\n"],
            ["\n indented\nplain\n", ">2\n  \n   indented\n  plain\n"],
            ["first\n\n indented\n\nthird\n", ">\n  first\n  \n   indented\n  \n  third\n"],
            ["first\n\tindented\nthird\n", ">\n  first\n  \tindented\n  third\n"],
            ["\ttab-indented\nplain\n", ">\n  \ttab-indented\n  plain\n"],
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ($cases as [$value, $expected]) {
            $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: 'folded'));

            self::assertSame($expected, $yaml);
            self::assertSame($value, $parser->parse($yaml));
        }
    }

    public function testBlockScalarsPreserveDocumentMarkersAndCommentLookingContent(): void
    {
        $values = [
            "---\n...\n# this is scalar content\n",
            "before\n---\n...\n# this is scalar content\nafter\n",
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ($values as $value) {
            foreach (['literal', 'folded'] as $style) {
                $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: $style));

                self::assertSame($value, $parser->parse($yaml), "{$style} scalar content");
            }
        }
    }

    public function testBlockScalarsPreserveTrailingWhitespaceOnContentLines(): void
    {
        $values = [
            "first line  \nsecond line\t\n",
            "first line\n  \nsecond line  ",
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ($values as $value) {
            foreach (['literal', 'folded'] as $style) {
                $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value, style: $style));

                self::assertSame($value, $parser->parse($yaml), sprintf('%s scalar %s', $style, bin2hex($value)));
            }
        }
    }

    public function testCarriageReturnsUseEscapedStylesAndRejectUnrepresentableStyles(): void
    {
        $value = "first\rsecond";
        $dumper = new YamlDumper();
        $parser = new YamlParser(preferPlainArrays: true);

        foreach (['auto', 'single', 'double'] as $style) {
            $yaml = $dumper->dumpNode(new ScalarNode($value, style: $style));
            self::assertSame($value, $parser->parse($yaml), "{$style} style");
        }

        foreach (['plain', 'literal', 'folded'] as $style) {
            try {
                $dumper->dumpNode(new ScalarNode($value, style: $style));
                self::fail("Expected {$style} style to reject carriage returns.");
            } catch (YamlDumperException) {
                self::assertTrue(true);
            }
        }
    }

    public function testBlockScalarIndentIndicatorsRespectYamlDigitLimit(): void
    {
        $value = " indented\n";
        $parser = new YamlParser(preferPlainArrays: true);
        $validYaml = (new YamlDumper(new DumpingConfig(indent: 9)))
            ->dumpNode(new ScalarNode($value, style: 'literal'));

        self::assertStringStartsWith("|9\n", $validYaml);
        self::assertSame($value, $parser->parse($validYaml));

        try {
            (new YamlDumper(new DumpingConfig(indent: 10)))
                ->dumpNode(new ScalarNode($value, style: 'literal'));
            self::fail('An explicit indentation indicator cannot exceed one digit.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('indicator range', $exception->getMessage());
        }

        self::assertSame(
            "|\n          plain\n",
            (new YamlDumper(new DumpingConfig(indent: 10)))
                ->dumpNode(new ScalarNode("plain\n", style: 'literal')),
        );
    }

    public function testRejectsBlockScalarStylesWhenContentCannotBePreserved(): void
    {
        $dumper = new YamlDumper();

        try {
            $dumper->dumpNode(new SequenceNode(
                [new ScalarNode("first\nsecond", style: 'literal')],
                style: 'flow',
            ));
            self::fail('Expected flow context to reject block scalars.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('flow context', $exception->getMessage());
        }
    }

    public function testFormatsIntegerBoundariesAndSpecialFloats(): void
    {
        $value = [
            'minimum' => PHP_INT_MIN,
            'maximum' => PHP_INT_MAX,
            'positiveInfinity' => INF,
            'negativeInfinity' => -INF,
            'notANumber' => NAN,
        ];
        $yaml = (new YamlDumper())->dump($value);
        $parsed = (new YamlParser(preferPlainArrays: true))->parse($yaml);

        self::assertSame(PHP_INT_MIN, $parsed['minimum']);
        self::assertSame(PHP_INT_MAX, $parsed['maximum']);
        self::assertSame(INF, $parsed['positiveInfinity']);
        self::assertSame(-INF, $parsed['negativeInfinity']);
        self::assertNan($parsed['notANumber']);
    }

    public function testFiniteFloatsRoundTripRegardlessOfSerializePrecision(): void
    {
        $precision = ini_get('serialize_precision');
        self::assertIsString($precision);
        $values = [
            1.2345678901234567, -1.2345678901234567, 0.1, 1.0, -0.0, 0.0,
            PHP_FLOAT_MIN, PHP_FLOAT_MAX, -PHP_FLOAT_MAX, 5e-324, -5e-324, 1e20,
        ];
        $dumper = new YamlDumper();
        $parser = new YamlParser(preferPlainArrays: true);

        try {
            foreach (['0', '1', '3', '14', '17', '-1'] as $setting) {
                self::assertNotFalse(ini_set('serialize_precision', $setting));
                $yaml = $dumper->dump($values);
                $parsed = $parser->parse($yaml);
                $documentYaml = $dumper->dumpDocuments($values);
                $documents = $parser->parse($documentYaml, false);
                foreach ($values as $index => $expected) {
                    self::assertIsFloat($parsed[$index], "precision {$setting}, index {$index}: {$yaml}");
                    self::assertSame(pack('d', $expected), pack('d', $parsed[$index]), "precision {$setting}, index {$index}: {$yaml}");
                    self::assertIsFloat($documents[$index]);
                    self::assertSame(pack('d', $expected), pack('d', $documents[$index]), "precision {$setting}, document {$index}: {$documentYaml}");
                    $scalarYaml = $dumper->dumpNode(new ScalarNode($expected));
                    $scalar = $parser->parse($scalarYaml);
                    self::assertIsFloat($scalar);
                    self::assertSame(pack('d', $expected), pack('d', $scalar), "precision {$setting}: {$scalarYaml}");
                }
                self::assertSame($setting, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testUsesYamlVersionWhenChoosingPlainStringScalars(): void
    {
        $yaml12 = (new YamlDumper())->dump(['yes', 'on']);
        $yaml11 = (new YamlDumper(new DumpingConfig(version: Version::VERSION_1_1)))->dump(['yes', 'on']);

        self::assertSame("- yes\n- on\n", $yaml12);
        self::assertSame("- 'yes'\n- 'on'\n", $yaml11);
        self::assertSame(['yes', 'on'], (new YamlParser(preferPlainArrays: true))->parse($yaml12));
    }

    public function testQuotesYaml11TimestampAndCaseInsensitiveNullStrings(): void
    {
        $yaml = (new YamlDumper(new DumpingConfig(version: Version::VERSION_1_1)))->dump([
            'date' => '2024-01-02',
            'time' => '12:30',
            'null' => 'nUlL',
        ]);

        self::assertSame("date: '2024-01-02'\ntime: '12:30'\n'null': 'nUlL'\n", $yaml);
    }

    public function testQuotesStringsAmbiguousToIndependentNumericSchemas(): void
    {
        $numeric = ['1_000', '0xA_B', '0o7_7', '1_0.5', '.1_5', '1_0e3'];
        $yaml11 = ['0b1010', '0b1_0', '1:02:03:04', '1_2:34', 'y', 'Y', 'n', 'N'];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ([Version::VERSION_1_1, Version::VERSION_1_2] as $version) {
            $values = $version === Version::VERSION_1_1 ? [...$numeric, ...$yaml11] : $numeric;
            foreach ([false, true] as $flow) {
                $dumper = new YamlDumper(new DumpingConfig(version: $version, flowCollections: $flow));
                foreach ($values as $value) {
                    self::assertSame("'{$value}'\n", $dumper->dump($value));
                    $yaml = $dumper->dumpNode(new MappingNode([[new ScalarNode($value), new ScalarNode($value)]]));
                    $directive = $version === Version::VERSION_1_1 ? "%YAML 1.1\n---\n" : '';
                    $root = $parser->parseGraph($directive . $yaml)->documents[0]->root;
                    self::assertInstanceOf(MappingNode::class, $root);
                    self::assertSame($value, $root->pairs[0][0]->value);
                    self::assertSame($value, $root->pairs[0][1]->value);
                    self::assertStringContainsString("'{$value}': '{$value}'", $yaml);

                    try {
                        $dumper->dumpNode(new ScalarNode($value, style: 'plain'));
                        self::fail("Ambiguous plain scalar {$value} must be rejected.");
                    } catch (YamlDumperException $exception) {
                        self::assertStringContainsString('plain scalar', $exception->getMessage());
                    }
                }
            }
        }

        $dumper = new YamlDumper();
        self::assertSame("- 0b1010\n- 1_000suffix\n- key_name\n", $dumper->dump(['0b1010', '1_000suffix', 'key_name']));
    }

    public function testDumpsEmptyCollectionsAndStdClassMappings(): void
    {
        $emptyObject = new \stdClass();
        $emptySequence = new \ArrayObject();

        self::assertSame("{}\n", (new YamlDumper())->dump($emptyObject));
        self::assertSame("[]\n", (new YamlDumper())->dump($emptySequence));
        self::assertSame("name: Ada\n", (new YamlDumper())->dump((object) ['name' => 'Ada']));
    }

    public function testStdClassNumericPropertyNamesRemainStringKeys(): void
    {
        $object = new \stdClass();
        $object->{'0'} = 'zero';
        $object->{'-1'} = 'negative';
        $object->{'01'} = 'leading';
        $object->normal = 'ordinary';
        $parser = new YamlParser();

        foreach ([false, true] as $flow) {
            $dumper = new YamlDumper(new DumpingConfig(flowCollections: $flow));
            $yaml = $dumper->dump($object);
            self::assertStringContainsString("'0': zero", $yaml);
            self::assertStringContainsString("'-1': negative", $yaml);
            $root = $parser->parseGraph($yaml)->documents[0]->root;
            self::assertInstanceOf(MappingNode::class, $root);
            self::assertSame(['0', '-1', '01', 'normal'], array_map(
                static fn (array $pair): mixed => $pair[0]->value,
                $root->pairs,
            ));

            $arrayYaml = $dumper->dump([0 => 'zero', 2 => 'two']);
            $arrayRoot = $parser->parseGraph($arrayYaml)->documents[0]->root;
            self::assertInstanceOf(MappingNode::class, $arrayRoot);
            self::assertSame([0, 2], array_map(static fn (array $pair): mixed => $pair[0]->value, $arrayRoot->pairs));

            $sharedYaml = $dumper->dump(['first' => $object, 'second' => $object]);
            $sharedRoot = $parser->parseGraph($sharedYaml)->documents[0]->root;
            self::assertInstanceOf(MappingNode::class, $sharedRoot->pairs[0][1]);
            self::assertSame('0', $sharedRoot->pairs[0][1]->pairs[0][0]->value);
            self::assertInstanceOf(AliasNode::class, $sharedRoot->pairs[1][1]);
            self::assertSame($sharedRoot->pairs[0][1]->anchor(), $sharedRoot->pairs[1][1]->name);

            $documentRoot = $parser->parseGraph($dumper->dumpDocuments([$object]))->documents[0]->root;
            self::assertInstanceOf(MappingNode::class, $documentRoot);
            self::assertSame('0', $documentRoot->pairs[0][0]->value);
        }
    }

    public function testGraphNodesPreserveEmptyCollectionKindsAndScalarTags(): void
    {
        $dumper = new YamlDumper();
        $mapping = new MappingNode([]);
        $sequence = new SequenceNode([]);
        $taggedString = new ScalarNode('42', '!!str');

        self::assertSame("{}\n", $dumper->dumpNode($mapping));
        self::assertSame("[]\n", $dumper->dumpNode($sequence));
        self::assertSame("!!str '42'\n", $dumper->dumpNode($taggedString));
        self::assertSame('42', (new YamlParser(preferPlainArrays: true))->parse($dumper->dumpNode($taggedString)));
    }

    public function testEscapesControlCharactersInValueAndExplicitSingleQuotedStyles(): void
    {
        $codePoints = [...range(0, 31), ...range(0x7f, 0x9f), 0x2028, 0x2029];
        $dumper = new YamlDumper();
        $parser = new YamlParser();

        foreach ($codePoints as $codePoint) {
            $value = 'a' . mb_chr($codePoint, 'UTF-8') . 'b';
            $valueYaml = $dumper->dump($value);
            $singleYaml = $dumper->dumpNode(new ScalarNode($value, style: 'single'));

            self::assertSame($value, $parser->parse($valueYaml), sprintf('value U+%04X', $codePoint));
            self::assertSame($value, $parser->parse($singleYaml), sprintf('single U+%04X', $codePoint));
        }
    }

    public function testRejectsUtf8StringsContainingNonCharactersInAllStyles(): void
    {
        $dumper = new YamlDumper();
        $invalidValues = ["\u{FFFE}", "\u{FFFF}"];

        foreach ($invalidValues as $value) {
            foreach ([false, true] as $isKey) {
                try {
                    $dumper->dump($isKey ? [$value => 'value'] : $value);
                    self::fail('YAML non-characters must be rejected.');
                } catch (YamlDumperException $exception) {
                    self::assertStringContainsString('cannot represent', $exception->getMessage());
                }
            }

            foreach (['auto', 'plain', 'single', 'double', 'literal', 'folded'] as $style) {
                $node = new ScalarNode($value, style: $style);
                try {
                    $dumper->dumpNode($node);
                    self::fail("YAML non-character unexpectedly accepted in {$style} style.");
                } catch (YamlDumperException $exception) {
                    self::assertStringContainsString('cannot represent', $exception->getMessage());
                }
            }
        }
    }

    public function testAllowsUnicodeCodePointsInsideYamlPrintableRanges(): void
    {
        $dumper = new YamlDumper();
        $parser = new YamlParser();

        foreach (["\u{FDD0}", "\u{10FFFF}"] as $value) {
            self::assertSame($value, $parser->parse($dumper->dump($value)));
            self::assertSame('value', $parser->parse($dumper->dump([$value => 'value']))[$value]);

            foreach (['auto', 'plain', 'single', 'double', 'literal', 'folded'] as $style) {
                $yaml = $dumper->dumpNode(new ScalarNode($value, style: $style));
                self::assertSame($value, $parser->parse($yaml), sprintf('U+%04X in %s style', mb_ord($value, 'UTF-8'), $style));
            }
        }
    }

    public function testParserGraphCapturesCollectionKindsAndDocumentBoundaries(): void
    {
        $stream = (new YamlParser())->parseGraph("---\n{}\n---\n[]\n");

        self::assertCount(2, $stream->documents);
        self::assertInstanceOf(MappingNode::class, $stream->documents[0]->root);
        self::assertInstanceOf(SequenceNode::class, $stream->documents[1]->root);
        self::assertSame("---\n{}\n---\n[]\n", (new YamlDumper())->dumpStream($stream));
    }

    public function testParserGraphPreservesUnanchoredMappingsWithInternalMarkerKeys(): void
    {
        $yaml = "__yaml_forward_alias__: literal\n";
        $root = (new YamlParser())->parseGraph($yaml)->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('__yaml_forward_alias__', $root->pairs[0][0]->value);
        self::assertSame('literal', $root->pairs[0][1]->value);
    }

    public function testParserGraphStillRejectsUnknownAliases(): void
    {
        $this->expectException(ResolverException::class);
        $this->expectExceptionMessage('Unknown alias: *missing');

        (new YamlParser())->parseGraph("value: *missing\n");
    }

    public function testParserGraphPreservesDocumentDirectivesAndTagHandles(): void
    {
        $yaml = "%YAML 1.2\n%TAG !e! tag:example.com,2026:\n---\nvalue: !e!kind raw\n";
        $graph = (new YamlParser())->parseGraph($yaml);
        $document = $graph->documents[0];
        $root = $document->root;

        self::assertSame(['%YAML 1.2', '%TAG !e! tag:example.com,2026:'], $document->directives);
        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('!e!kind', $root->pairs[0][1]->tag());

        $output = (new YamlDumper())->dumpStream($graph);
        self::assertSame(
            "%YAML 1.2\n%TAG !e! tag:example.com,2026:\n---\nvalue: !e!kind raw\n",
            $output,
        );
        self::assertInstanceOf(\MaxBeckers\YamlParser\Node\StreamNode::class, (new YamlParser())->parseGraph($output));
    }

    public function testCustomTagHandlesRoundTripOnCollectionsAndNestedNodes(): void
    {
        $yaml = <<<'YAML'
%TAG !e! tag:example.com,2026:
---
!e!root
items: !e!sequence [!e!value first, second]
object: !e!mapping {name: Ada}
YAML;
        $parser = new YamlParser();
        $graph = $parser->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('!e!root', $root->tag());
        self::assertSame('!e!sequence', $root->pairs[0][1]->tag());
        self::assertSame('!e!value', $root->pairs[0][1]->items[0]->tag());
        self::assertSame('!e!mapping', $root->pairs[1][1]->tag());

        $output = (new YamlDumper())->dumpStream($graph);
        $reparsed = $parser->parseGraph($output)->documents[0];

        self::assertSame(['%TAG !e! tag:example.com,2026:'], $reparsed->directives);
        self::assertSame('!e!root', $reparsed->root->tag());
        self::assertSame('!e!sequence', $reparsed->root->pairs[0][1]->tag());
        self::assertSame('!e!value', $reparsed->root->pairs[0][1]->items[0]->tag());
        self::assertSame('!e!mapping', $reparsed->root->pairs[1][1]->tag());
    }

    public function testStreamUsesEachDocumentVersionForScalarResolution(): void
    {
        $stream = new StreamNode([
            new DocumentNode(new ScalarNode('yes'), ['%YAML 1.1']),
            new DocumentNode(new ScalarNode('yes'), ['%YAML 1.2']),
            new DocumentNode(new ScalarNode('yes')),
        ]);
        $dumper = new YamlDumper();
        $yaml = $dumper->dumpStream($stream);

        self::assertSame("%YAML 1.1\n---\n'yes'\n...\n%YAML 1.2\n---\nyes\n---\nyes\n", $yaml);
        self::assertSame(['yes', 'yes', 'yes'], (new YamlParser(preferPlainArrays: true))->parse($yaml, false));
        self::assertSame("yes\n", $dumper->dumpNode(new ScalarNode('yes')));
        $captured = (new YamlParser())->parseGraph("%YAML 1.1\n---\n'yes'\n");
        self::assertSame("%YAML 1.1\n---\n'yes'\n", $dumper->dumpStream($captured));

        $yaml11 = (new YamlDumper(new DumpingConfig(version: Version::VERSION_1_1)))->dumpStream($stream);
        self::assertSame("%YAML 1.1\n---\n'yes'\n...\n%YAML 1.2\n---\nyes\n---\n'yes'\n", $yaml11);
        self::assertSame(['yes', 'yes', 'yes'], (new YamlParser(preferPlainArrays: true))->parse($yaml11, false));
    }

    public function testStreamResetsVersionAfterPlainScalarValidationFails(): void
    {
        $dumper = new YamlDumper();
        $stream = new StreamNode([
            new DocumentNode(new ScalarNode('yes', style: 'plain'), ['%YAML 1.1']),
        ]);

        try {
            $dumper->dumpStream($stream);
            self::fail('An ambiguous explicit plain scalar must be rejected.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('plain', $exception->getMessage());
        }

        self::assertSame("yes\n", $dumper->dump('yes'));
        self::assertSame("yes\n", $dumper->dumpNode(new ScalarNode('yes')));
    }

    public function testStreamTerminatesPreviousDocumentBeforeTagDirectives(): void
    {
        $stream = new StreamNode([
            new DocumentNode(new ScalarNode('first')),
            new DocumentNode(new ScalarNode('second', '!e!kind'), ['%TAG !e! tag:example.com,2026:']),
        ]);
        $expected = "---\nfirst\n...\n%TAG !e! tag:example.com,2026:\n---\n!e!kind second\n";
        $yaml = (new YamlDumper())->dumpStream($stream);

        self::assertSame($expected, $yaml);
        $roundTrip = (new YamlParser())->parseGraph($yaml);
        self::assertSame(['%TAG !e! tag:example.com,2026:'], $roundTrip->documents[1]->directives);
        self::assertSame('!e!kind', $roundTrip->documents[1]->root->tag());
        $marked = (new YamlDumper(new DumpingConfig(emitDocumentEndMarker: true)))->dumpStream($stream);
        self::assertSame($expected . "...\n", $marked);
    }

    public function testGraphDumperRequiresTagHandlesWithinEachDocument(): void
    {
        $node = new ScalarNode('value', '!e!kind');
        $dumper = new YamlDumper();

        try {
            $dumper->dumpStream(new StreamNode([new DocumentNode($node)]));
            self::fail('An undeclared tag handle must not be emitted.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('not declared for this document', $exception->getMessage());
        }

        $stream = new StreamNode([
            new DocumentNode($node, ['%TAG !e! tag:example.com,2026:']),
            new DocumentNode($node),
        ]);
        try {
            $dumper->dumpStream($stream);
            self::fail('Tag handles must not leak across document boundaries.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('not declared for this document', $exception->getMessage());
        }
    }

    public function testDocumentRejectsDuplicateYamlAndTagDirectives(): void
    {
        try {
            new DocumentNode(new ScalarNode('value'), ['%YAML 1.2', '%YAML 1.1']);
            self::fail('A document cannot declare multiple YAML versions.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('only one YAML version', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('declared more than once');
        new DocumentNode(new ScalarNode('value'), [
            '%TAG !e! tag:example.com,2026:',
            '%TAG !e! tag:example.org,2026:',
        ]);
    }

    public function testParserGraphRetainsFlowCollectionMappingKeys(): void
    {
        $stream = (new YamlParser())->parseGraph('[first, second]: value');
        $root = $stream->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertInstanceOf(SequenceNode::class, $root->pairs[0][0]);
        self::assertSame("? [first, second]\n: value\n", (new YamlDumper())->dumpStream($stream));
    }

    public function testParserGraphPreservesExplicitBlockComplexKeys(): void
    {
        $graph = (new YamlParser())->parseGraph("? [first, second]\n: value\n? 42\n: answer");
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertInstanceOf(SequenceNode::class, $root->pairs[0][0]);
        self::assertSame(42, $root->pairs[1][0]->value);
        self::assertSame(
            "? [first, second]\n: value\n42: answer\n",
            (new YamlDumper())->dumpStream($graph),
        );
    }

    public function testParserGraphPreservesPlainKeyTypesAndLiteralMergeKeys(): void
    {
        $stream = (new YamlParser())->parseGraph(<<<'YAML'
true: yes
42: answer
"null": text
"<<": literal
<<: {base: value}
YAML);
        $root = $stream->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertTrue($root->pairs[0][0]->value);
        self::assertSame(42, $root->pairs[1][0]->value);
        self::assertSame('null', $root->pairs[2][0]->value);
        self::assertNull($root->pairs[2][0]->tag());
        self::assertSame('<<', $root->pairs[3][0]->value);
        self::assertNull($root->pairs[3][0]->tag());
        self::assertSame('!!merge', $root->pairs[4][0]->tag());
        $output = (new YamlDumper())->dumpStream($stream);
        self::assertStringContainsString("'<<': literal", $output);
        self::assertStringContainsString("\n<<:", $output);

        $parsed = (new YamlParser())->parse($output);
        self::assertSame('literal', $parsed['<<']);
    }

    public function testTaggedPlainScalarKeysRetainTaggedValuesAndSourceContent(): void
    {
        $yaml = <<<'YAML'
!!str 001: string
!!int 01: integer
outer:
  !!str 001: nested
flow: {!!str 001: flow-string, !!int 01: flow-integer}
nullFlow: {!!null null: flow-null}
YAML;
        $parser = new YamlParser(preferPlainArrays: true);
        $parsed = $parser->parse($yaml);

        self::assertSame('string', $parsed['001']);
        self::assertSame('integer', $parsed[1]);
        self::assertSame('nested', $parsed['outer']['001']);
        self::assertSame('flow-string', $parsed['flow']['001']);
        self::assertSame('flow-integer', $parsed['flow'][1]);
        self::assertSame('flow-null', $parsed['nullFlow']['null']);

        $graph = (new YamlParser())->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $graph);
        self::assertSame('001', $graph->pairs[0][0]->value);
        self::assertSame('!!str', $graph->pairs[0][0]->tag());
        self::assertSame('001', $graph->pairs[0][0]->sourceValue);
        self::assertSame(1, $graph->pairs[1][0]->value);
        self::assertSame('!!int', $graph->pairs[1][0]->tag());
        self::assertSame('01', $graph->pairs[1][0]->sourceValue);
        $nullFlow = $graph->pairs[4][1];
        self::assertInstanceOf(MappingNode::class, $nullFlow);
        self::assertNull($nullFlow->pairs[0][0]->value);
        self::assertSame('!!null', $nullFlow->pairs[0][0]->tag());

        $reparsedGraph = (new YamlParser())->parseGraph((new YamlDumper())->dumpStream(
            (new YamlParser())->parseGraph($yaml),
        ))->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsedGraph);
        self::assertSame('001', $reparsedGraph->pairs[0][0]->value);
        self::assertSame(1, $reparsedGraph->pairs[1][0]->value);
        self::assertSame('!!int', $reparsedGraph->pairs[1][0]->tag());
    }

    public function testGraphRoundTripsExplicitTimestampAndBinaryTagsWithoutTransformingSource(): void
    {
        $yaml = "date: !!timestamp 2001-12-14T21:59:43.10-05:00\nbinary: !!binary SGVsbG8=\n";
        $parser = new YamlParser();
        $graph = $parser->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('!!timestamp', $root->pairs[0][1]->tag());
        self::assertSame('2001-12-14T21:59:43.10-05:00', $root->pairs[0][1]->value);
        self::assertSame('2001-12-14T21:59:43.10-05:00', $root->pairs[0][1]->sourceValue);
        self::assertSame('!!binary', $root->pairs[1][1]->tag());
        self::assertSame('SGVsbG8=', $root->pairs[1][1]->value);
        self::assertSame('SGVsbG8=', $root->pairs[1][1]->sourceValue);

        $reparsed = $parser->parseGraph((new YamlDumper())->dumpStream($graph));
        $reparsedRoot = $reparsed->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsedRoot);
        self::assertSame('!!timestamp', $reparsedRoot->pairs[0][1]->tag());
        self::assertSame('2001-12-14T21:59:43.10-05:00', $reparsedRoot->pairs[0][1]->value);
        self::assertSame('2001-12-14T21:59:43.10-05:00', $reparsedRoot->pairs[0][1]->sourceValue);
        self::assertSame('!!binary', $reparsedRoot->pairs[1][1]->tag());
        self::assertSame('SGVsbG8=', $reparsedRoot->pairs[1][1]->value);
        self::assertSame('SGVsbG8=', $reparsedRoot->pairs[1][1]->sourceValue);
    }

    public function testGraphPreservesRepeatedMergeEntriesAndValueModeUsesFirstSource(): void
    {
        $yaml = <<<'YAML'
first: &first {shared: first, firstOnly: one}
second: &second {shared: second, secondOnly: two}
merged:
  <<: *first
  <<: *second
YAML;
        $parser = new YamlParser();
        $graph = $parser->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        $merged = $root->pairs[2][1];
        self::assertInstanceOf(MappingNode::class, $merged);
        self::assertCount(2, $merged->pairs);
        self::assertInstanceOf(AliasNode::class, $merged->pairs[0][1]);
        self::assertSame('first', $merged->pairs[0][1]->name);
        self::assertInstanceOf(AliasNode::class, $merged->pairs[1][1]);
        self::assertSame('second', $merged->pairs[1][1]->name);

        $output = (new YamlDumper())->dumpStream($graph);
        $reparsed = $parser->parseGraph($output)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        self::assertCount(2, $reparsed->pairs[2][1]->pairs);

        $resolved = (new YamlParser(preferPlainArrays: true))->parse($output);
        self::assertSame([
            'shared' => 'first',
            'firstOnly' => 'one',
            'secondOnly' => 'two',
        ], $resolved['merged']);
    }

    public function testParserGraphCapturesAnchorsAliasesTagsAndMergeEntries(): void
    {
        $stream = (new YamlParser())->parseGraph(<<<'YAML'
defaults: &settings {enabled: true}
copy: *settings
text: !!str 001
custom: !example raw
merged: {<<: *settings, local: yes}
YAML);
        $root = $stream->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertInstanceOf(MappingNode::class, $root->pairs[0][1]);
        self::assertSame('settings', $root->pairs[0][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertSame('settings', $root->pairs[1][1]->name);
        self::assertSame('!!str', $root->pairs[2][1]->tag());
        self::assertSame('001', $root->pairs[2][1]->value);
        self::assertSame('!example', $root->pairs[3][1]->tag());
        self::assertSame('raw', $root->pairs[3][1]->sourceValue);

        $typed = (new YamlParser())->parseGraph('value: !!int 001');
        $typedScalar = $typed->documents[0]->root->pairs[0][1];
        self::assertSame(1, $typedScalar->value);
        self::assertSame('001', $typedScalar->sourceValue);

        $merge = $root->pairs[4][1];
        self::assertInstanceOf(MappingNode::class, $merge);
        self::assertSame('<<', $merge->pairs[0][0]->value);
        self::assertInstanceOf(AliasNode::class, $merge->pairs[0][1]);

        $output = (new YamlDumper())->dumpStream($stream);
        self::assertStringContainsString("merged:\n  <<: *settings\n  local: yes\n", $output);
        $reparsed = (new YamlParser())->parseGraph($output)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        $reparsedMerge = $reparsed->pairs[4][1];
        self::assertInstanceOf(MappingNode::class, $reparsedMerge);
        self::assertSame('!!merge', $reparsedMerge->pairs[0][0]->tag());
        self::assertInstanceOf(AliasNode::class, $reparsedMerge->pairs[0][1]);
    }

    public function testParserGraphAttachesInlinePropertiesToImplicitMappingKeys(): void
    {
        $yaml = "&key name: value\ncopy: *key\n";
        $stream = (new YamlParser())->parseGraph($yaml);
        $root = $stream->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertNull($root->anchor());
        self::assertSame('key', $root->pairs[0][0]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertSame('key', $root->pairs[1][1]->name);

        $tagged = (new YamlParser())->parseGraph("!!str name: value\n");
        $taggedRoot = $tagged->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $taggedRoot);
        self::assertNull($taggedRoot->tag());
        self::assertSame('!!str', $taggedRoot->pairs[0][0]->tag());
    }

    public function testParserGraphCapturesAnchoredAliasAndTaggedEmptyFlowKeys(): void
    {
        $flow = (new YamlParser())->parseGraph(
            "{&key value: item, *key: alias-value, !!str '': empty-key}\n",
        )->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $flow);
        self::assertSame('key', $flow->pairs[0][0]->anchor());
        self::assertInstanceOf(AliasNode::class, $flow->pairs[1][0]);
        self::assertSame('key', $flow->pairs[1][0]->name);
        self::assertSame('', $flow->pairs[2][0]->value);
        self::assertSame('!!str', $flow->pairs[2][0]->tag());

        $block = (new YamlParser())->parseGraph("&a a: &b b\n*b: *a\n")->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $block);
        self::assertInstanceOf(AliasNode::class, $block->pairs[1][0]);
        self::assertSame('b', $block->pairs[1][0]->name);
    }

    public function testFlowCollectionPropertiesAreNotAssignedToInnerMappingKeys(): void
    {
        $parser = new YamlParser();
        $inputs = [
            '{first: &shared {inner: value}, second: *shared}',
            '[&shared {inner: value}, *shared]',
            '{first: &shared {inner: value}, nested: {copy: *shared}}',
        ];
        foreach ($inputs as $input) {
            $graph = $parser->parseGraph($input);
            $root = $graph->documents[0]->root;
            $collection = $root instanceof SequenceNode ? $root->items[0] : $root->pairs[0][1];
            self::assertInstanceOf(MappingNode::class, $collection);
            self::assertSame('shared', $collection->anchor(), $input);
            self::assertNull($collection->pairs[0][0]->anchor(), $input);
            $roundTrip = $parser->parseGraph((new YamlDumper())->dumpStream($graph));
            $roundRoot = $roundTrip->documents[0]->root;
            $roundCollection = $roundRoot instanceof SequenceNode ? $roundRoot->items[0] : $roundRoot->pairs[0][1];
            self::assertSame('shared', $roundCollection->anchor(), $input);
        }

        $tagged = $parser->parseGraph('{first: !example {inner: value}, second: value}')->documents[0]->root;
        self::assertSame('!example', $tagged->pairs[0][1]->tag());
        self::assertNull($tagged->pairs[0][1]->pairs[0][0]->tag());
    }

    public function testGraphDumperDelimitsScalarBeforeComplexMappingKey(): void
    {
        $mapping = new MappingNode([
            [new ScalarNode('c'), new ScalarNode('d')],
            [new ScalarNode('count'), new ScalarNode(5)],
            [
                new SequenceNode([new ScalarNode('seq1')]),
                new SequenceNode([new ScalarNode('seq2')]),
            ],
        ]);
        $dumper = new YamlDumper();
        $yaml = $dumper->dumpStream(new StreamNode([new DocumentNode($mapping)]));

        self::assertSame("{c: d, count: 5, [seq1]: [seq2]}\n", $yaml);

        $roundTrip = (new YamlParser())->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $roundTrip);
        self::assertSame('d', $roundTrip->pairs[0][1]->value);
        self::assertSame(5, $roundTrip->pairs[1][1]->value);
        self::assertInstanceOf(SequenceNode::class, $roundTrip->pairs[2][0]);
        self::assertSame('seq1', $roundTrip->pairs[2][0]->items[0]->value);
    }

    public function testParserGraphDoesNotInvokeCustomTagHandlers(): void
    {
        $called = false;
        $registry = new \MaxBeckers\YamlParser\Tag\TagRegistry();
        $registry->register(new \MaxBeckers\YamlParser\Tag\CustomTagHandler(
            '!example',
            static function (mixed $value) use (&$called): string {
                $called = true;

                return 'transformed';
            },
        ));

        $stream = (new YamlParser(tagRegistry: $registry))->parseGraph('!example original');

        self::assertFalse($called);
        self::assertSame('original', $stream->documents[0]->root->value);
        self::assertSame('!example', $stream->documents[0]->root->tag());
    }

    public function testGraphMappingPreservesOrderAndComplexKeys(): void
    {
        $node = new MappingNode([
            [new SequenceNode([new ScalarNode('first'), new ScalarNode('second')]), new ScalarNode('value')],
            [new ScalarNode('ordinary'), new ScalarNode('last')],
        ]);

        self::assertSame("? [first, second]\n: value\nordinary: last\n", (new YamlDumper())->dumpNode($node));
    }

    public function testGraphMappingRoundTripsNullAndComplexKeys(): void
    {
        $node = new MappingNode([
            [new ScalarNode(null), new ScalarNode('null key')],
            [new SequenceNode([new ScalarNode('part')]), new ScalarNode('sequence key')],
            [new MappingNode([[new ScalarNode('nested'), new ScalarNode(true)]]), new ScalarNode('mapping key')],
        ]);
        $yaml = (new YamlDumper())->dumpNode($node);

        self::assertSame(
            "{null: 'null key', [part]: 'sequence key', {nested: true}: 'mapping key'}\n",
            $yaml,
        );

        $reparsed = (new YamlParser())->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        self::assertCount(3, $reparsed->pairs);
        self::assertNull($reparsed->pairs[0][0]->value);
        self::assertInstanceOf(SequenceNode::class, $reparsed->pairs[1][0]);
        self::assertInstanceOf(MappingNode::class, $reparsed->pairs[2][0]);
        self::assertSame('mapping key', $reparsed->pairs[2][1]->value);
    }

    public function testGraphMappingRetainsDuplicatePairsAndScalarKeyTypes(): void
    {
        $node = new MappingNode([
            [new ScalarNode('duplicate'), new ScalarNode('first')],
            [new ScalarNode('duplicate'), new ScalarNode('last')],
            [new ScalarNode(1), new ScalarNode('integer key')],
            [new ScalarNode('1', '!!str'), new ScalarNode('string key')],
        ]);
        $dumper = new YamlDumper();
        $yaml = $dumper->dumpNode($node);

        self::assertSame(
            "duplicate: first\nduplicate: last\n1: 'integer key'\n!!str '1': 'string key'\n",
            $yaml,
        );

        $reparsed = (new YamlParser())->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        self::assertCount(4, $reparsed->pairs);
        self::assertSame('duplicate', $reparsed->pairs[0][0]->value);
        self::assertSame('first', $reparsed->pairs[0][1]->value);
        self::assertSame('duplicate', $reparsed->pairs[1][0]->value);
        self::assertSame('last', $reparsed->pairs[1][1]->value);
        self::assertSame(1, $reparsed->pairs[2][0]->value);
        self::assertSame('!!str', $reparsed->pairs[3][0]->tag());
        self::assertSame('1', $reparsed->pairs[3][0]->value);

        $parsedValues = (new YamlParser(preferPlainArrays: true))->parse($yaml);
        self::assertSame(['duplicate' => 'last', 1 => 'string key'], $parsedValues);
    }

    public function testGraphAnchorsAndAliasesPreserveCollectionIdentity(): void
    {
        $base = new MappingNode(
            [[new ScalarNode('role'), new ScalarNode('worker')]],
            nodeAnchor: 'defaults',
        );
        $root = new MappingNode([
            [new ScalarNode('base'), $base],
            [new ScalarNode('copy'), new AliasNode('defaults')],
        ]);
        $yaml = (new YamlDumper())->dumpNode($root);
        $parsed = (new YamlParser())->parse($yaml);

        self::assertSame("base: &defaults\n  role: worker\ncopy: *defaults\n", $yaml);
        self::assertSame($parsed['base'], $parsed['copy']);
    }

    public function testTaggedAnchoredCollectionsRoundTripInBlockAndFlowStyles(): void
    {
        foreach (['block', 'flow'] as $style) {
            $collection = new SequenceNode(
                [new ScalarNode('one'), new ScalarNode('two')],
                '!items',
                'items',
                $style,
            );
            $root = new MappingNode([
                [new ScalarNode('definition'), $collection],
                [new ScalarNode('reference'), new AliasNode('items')],
            ]);
            $yaml = (new YamlDumper())->dumpNode($root);
            $graph = (new YamlParser())->parseGraph($yaml);
            $parsedRoot = $graph->documents[0]->root;

            self::assertInstanceOf(MappingNode::class, $parsedRoot);
            self::assertInstanceOf(SequenceNode::class, $parsedRoot->pairs[0][1]);
            self::assertSame('!items', $parsedRoot->pairs[0][1]->tag());
            self::assertSame('items', $parsedRoot->pairs[0][1]->anchor());
            self::assertInstanceOf(AliasNode::class, $parsedRoot->pairs[1][1]);
            self::assertSame('items', $parsedRoot->pairs[1][1]->name);

            $value = (new YamlParser())->parse($yaml);
            self::assertSame($value['definition'], $value['reference']);
        }
    }

    public function testGraphRoundTripsScalarAliasesAndDistinctEqualAnchors(): void
    {
        $yaml = <<<'YAML'
first: &one value
firstAlias: *one
second: &two value
secondAlias: *two
YAML;
        $parser = new YamlParser();
        $graph = $parser->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('one', $root->pairs[0][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertSame('one', $root->pairs[1][1]->name);
        self::assertSame('two', $root->pairs[2][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[3][1]);
        self::assertSame('two', $root->pairs[3][1]->name);

        $dumpedYaml = (new YamlDumper())->dumpStream($graph);
        $reparsedGraph = $parser->parseGraph($dumpedYaml);
        $reparsed = $reparsedGraph->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        self::assertSame('one', $reparsed->pairs[0][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $reparsed->pairs[1][1]);
        self::assertSame('one', $reparsed->pairs[1][1]->name);
        self::assertSame('two', $reparsed->pairs[2][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $reparsed->pairs[3][1]);
        self::assertSame('two', $reparsed->pairs[3][1]->name);
        $resolved = $parser->parse($dumpedYaml);
        self::assertSame('value', $resolved['first']);
        self::assertSame('value', $resolved['firstAlias']);
        self::assertSame('value', $resolved['second']);
        self::assertSame('value', $resolved['secondAlias']);
    }

    public function testGraphStreamResetsAnchorScopeAtEachDocument(): void
    {
        $stream = new StreamNode([
            new DocumentNode(new SequenceNode([new ScalarNode('value', nodeAnchor: 'item')])),
            new DocumentNode(new AliasNode('item')),
        ]);

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('no preceding anchor');
        (new YamlDumper())->dumpStream($stream);
    }

    public function testGraphStreamCanReuseAnchorNamesWithinEachDocument(): void
    {
        $stream = new StreamNode([
            new DocumentNode(new SequenceNode([
                new ScalarNode('first', nodeAnchor: 'item'),
                new AliasNode('item'),
            ])),
            new DocumentNode(new SequenceNode([
                new ScalarNode('second', nodeAnchor: 'item'),
                new AliasNode('item'),
            ])),
        ]);
        $yaml = (new YamlDumper())->dumpStream($stream);

        self::assertSame(2, substr_count($yaml, '&item'));
        self::assertSame(2, substr_count($yaml, '*item'));

        $reparsed = (new YamlParser())->parseGraph($yaml);
        self::assertCount(2, $reparsed->documents);
        foreach ($reparsed->documents as $document) {
            self::assertInstanceOf(SequenceNode::class, $document->root);
            self::assertSame('item', $document->root->items[0]->anchor());
            self::assertInstanceOf(AliasNode::class, $document->root->items[1]);
            self::assertSame('item', $document->root->items[1]->name);
        }
    }

    public function testGraphPreservesForwardAliasesButStandardDumpRejectsThem(): void
    {
        $yaml = <<<'YAML'
a: &a
  ref_b: *b
b: &b
  ref_a: *a
YAML;
        $parser = new YamlParser();
        $graph = $parser->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('a', $root->pairs[0][1]->anchor());
        self::assertInstanceOf(MappingNode::class, $root->pairs[0][1]);
        self::assertInstanceOf(AliasNode::class, $root->pairs[0][1]->pairs[0][1]);
        self::assertSame('b', $root->pairs[0][1]->pairs[0][1]->name);
        self::assertSame('b', $root->pairs[1][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]->pairs[0][1]);
        self::assertSame('a', $root->pairs[1][1]->pairs[0][1]->name);

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Alias *b has no preceding anchor');
        (new YamlDumper())->dumpStream($graph);
    }

    public function testGraphRejectsUndefinedAliasesAndUnsafeExplicitPlainScalars(): void
    {
        $dumper = new YamlDumper();
        try {
            $dumper->dumpNode(new AliasNode('missing'));
            self::fail('Expected undefined alias to be rejected.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('no preceding anchor', $exception->getMessage());
        }

        $this->expectException(YamlDumperException::class);
        $dumper->dumpNode(new ScalarNode('null', style: 'plain'));
    }

    public function testNodeConstructorsRejectMalformedTagsAnchorsStylesAndMappings(): void
    {
        $invalidNodes = [
            static fn () => new ScalarNode('value', 'not-a-tag'),
            static fn () => new ScalarNode('value', nodeAnchor: 'invalid anchor'),
            static fn () => new ScalarNode('value', style: 'block'),
            static fn () => new SequenceNode([new ScalarNode('value')], style: 'inline'),
            static fn () => new MappingNode([[new ScalarNode('key')]]),
        ];

        foreach ($invalidNodes as $createNode) {
            try {
                $createNode();
                self::fail('Expected malformed node construction to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testGraphAllowsExplicitFlowCollections(): void
    {
        $node = new SequenceNode(
            [new ScalarNode('a,b'), new ScalarNode('a?string'), new ScalarNode('text')],
            style: 'flow',
        );

        self::assertSame("['a,b', 'a?string', text]\n", (new YamlDumper())->dumpNode($node));
    }

    public function testGraphSupportsExpandedAndNonSpecificTags(): void
    {
        $dumper = new YamlDumper();

        self::assertSame("!<tag:example.com,2026:custom> value\n", $dumper->dumpNode(
            new ScalarNode('value', '!<tag:example.com,2026:custom>'),
        ));
        self::assertSame("! value\n", $dumper->dumpNode(new ScalarNode('value', '!')));
    }

    public function testGraphSupportsUnicodeAndPunctuationInAnchorNames(): void
    {
        $node = new MappingNode([
            [new ScalarNode('first'), new ScalarNode('value', nodeAnchor: 'a:')],
            [new ScalarNode('second'), new AliasNode('a:')],
            [new ScalarNode('third'), new ScalarNode('emoji', nodeAnchor: '😀')],
        ]);

        self::assertSame(
            "first: &yaml1 value\nsecond: *yaml1\nthird: &yaml2 emoji\n",
            (new YamlDumper())->dumpNode($node),
        );
    }

    public function testGraphRenamesRedeclaredAnchorsAndRebindsAliases(): void
    {
        $parser = new YamlParser();
        $graph = $parser->parseGraph(<<<'YAML'
first: &same one
second: &same two
third: *same
YAML);
        $original = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $original);
        self::assertSame('same', $original->pairs[0][1]->anchor());
        self::assertSame('same', $original->pairs[1][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $original->pairs[2][1]);
        self::assertSame('same', $original->pairs[2][1]->name);

        $yaml = (new YamlDumper())->dumpStream($graph);

        self::assertSame("first: &same one\nsecond: &yaml1 two\nthird: *yaml1\n", $yaml);
        $reparsedGraph = $parser->parseGraph($yaml);
        $reparsed = $reparsedGraph->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $reparsed);
        self::assertSame('same', $reparsed->pairs[0][1]->anchor());
        self::assertSame('yaml1', $reparsed->pairs[1][1]->anchor());
        self::assertInstanceOf(AliasNode::class, $reparsed->pairs[2][1]);
        self::assertSame('yaml1', $reparsed->pairs[2][1]->name);

        $parsed = $parser->parse($yaml);
        self::assertSame('two', $parsed['third']);
    }

    public function testGraphRenamesRedeclaredCollectionAnchorsWithoutMergingIdentity(): void
    {
        $parser = new YamlParser();
        $graph = $parser->parseGraph(<<<'YAML'
first: &same {id: first}
firstAlias: *same
second: &same {id: second}
secondAlias: *same
YAML);
        $yaml = (new YamlDumper())->dumpStream($graph);

        self::assertSame(
            "first: &same\n  id: first\nfirstAlias: *same\nsecond: &yaml1\n  id: second\nsecondAlias: *yaml1\n",
            $yaml,
        );

        $parsed = $parser->parse($yaml);
        self::assertSame($parsed['first'], $parsed['firstAlias']);
        self::assertSame($parsed['second'], $parsed['secondAlias']);
        self::assertNotSame($parsed['first'], $parsed['second']);
        self::assertSame('first', $parsed['first']['id']);
        self::assertSame('second', $parsed['second']['id']);
    }

    public function testGraphFlowMappingSeparatesAliasKeysFromValueIndicators(): void
    {
        $key = new SequenceNode([new ScalarNode('item')], nodeAnchor: 'key');
        $node = new MappingNode([
            [$key, new ScalarNode('first')],
            [new AliasNode('key'), new ScalarNode('second')],
        ], style: 'flow');

        self::assertSame("{&key [item]: first, *key : second}\n", (new YamlDumper())->dumpNode($node));
    }

    public function testGraphFlowMappingKeepsTaggedComplexKeysAndAliasesDistinct(): void
    {
        $anchoredKey = new SequenceNode(
            [new ScalarNode('kind')],
            '!e!key',
            'key',
        );
        $node = new MappingNode([
            [$anchoredKey, new ScalarNode('first')],
            [new AliasNode('key'), new ScalarNode('second')],
        ], style: 'flow');
        $stream = new StreamNode([
            new DocumentNode($node, ['%TAG !e! tag:example.com,2026:']),
        ]);
        $yaml = (new YamlDumper())->dumpStream($stream);
        $graph = (new YamlParser())->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('!e!key', $root->pairs[0][0]->tag());
        self::assertSame('key', $root->pairs[0][0]->anchor());
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][0]);
        self::assertSame('key', $root->pairs[1][0]->name);
        self::assertSame('second', $root->pairs[1][1]->value);
    }

    public function testParserGraphCapturesAnchoredMappingsWithAliasKeys(): void
    {
        $yaml = <<<'YAML'
top1:
  key1: &alias1 scalar1
top3: &node3
  *alias1: scalar3
YAML;
        $graph = (new YamlParser())->parseGraph($yaml);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        $anchoredMapping = $root->pairs[1][1];
        self::assertInstanceOf(MappingNode::class, $anchoredMapping);
        self::assertSame('node3', $anchoredMapping->anchor());
        self::assertInstanceOf(AliasNode::class, $anchoredMapping->pairs[0][0]);
        self::assertSame('alias1', $anchoredMapping->pairs[0][0]->name);

        $reparsed = (new YamlParser())->parseGraph((new YamlDumper())->dumpStream($graph));
        $reparsedMapping = $reparsed->documents[0]->root->pairs[1][1];
        self::assertInstanceOf(MappingNode::class, $reparsedMapping);
        self::assertInstanceOf(AliasNode::class, $reparsedMapping->pairs[0][0]);
        self::assertSame('alias1', $reparsedMapping->pairs[0][0]->name);
    }

    public function testParserGraphCapturesEmptyTaggedScalarsInFlowMappings(): void
    {
        $graph = (new YamlParser())->parseGraph('{foo : !!str, !!str : bar,}');
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('foo', $root->pairs[0][0]->value);
        self::assertSame('', $root->pairs[0][1]->value);
        self::assertSame('!!str', $root->pairs[0][1]->tag());
        self::assertSame('', $root->pairs[1][0]->value);
        self::assertSame('!!str', $root->pairs[1][0]->tag());
        self::assertSame('bar', $root->pairs[1][1]->value);

        $reparsed = (new YamlParser())->parseGraph((new YamlDumper())->dumpStream($graph));
        self::assertSame('', $reparsed->documents[0]->root->pairs[0][1]->value);
        self::assertSame('!!str', $reparsed->documents[0]->root->pairs[0][1]->tag());
    }

    public function testGraphEscapesControlCharactersInDoubleQuotedScalars(): void
    {
        $value = "backspace:\x08 tab:\t end\n";
        $yaml = (new YamlDumper())->dumpNode(new ScalarNode($value));
        $parsed = (new YamlParser())->parseGraph($yaml);

        self::assertSame($value, $parsed->documents[0]->root->value);
    }

    public function testValueDumpingPreservesSharedAndCyclicArrayObjectIdentity(): void
    {
        $shared = new \ArrayObject(['role' => 'worker']);
        $yaml = (new YamlDumper())->dump(['first' => $shared, 'second' => $shared]);
        $parsed = (new YamlParser())->parse($yaml);

        self::assertStringContainsString('&yaml1', $yaml);
        self::assertStringContainsString('*yaml1', $yaml);
        self::assertSame($parsed['first'], $parsed['second']);

        $cyclic = new \ArrayObject();
        $cyclic['self'] = $cyclic;
        $cycleYaml = (new YamlDumper())->dump($cyclic);
        $parsedCycle = (new YamlParser())->parse($cycleYaml);

        self::assertSame($parsedCycle, $parsedCycle['self']);
    }

    public function testStdClassPreservesSelfCyclesAndSharedChildIdentity(): void
    {
        $sharedChild = new \stdClass();
        $sharedChild->name = 'shared';
        $sharedChild->parent = null;
        $root = new \stdClass();
        $root->first = $sharedChild;
        $root->second = $sharedChild;
        $sharedChild->parent = $root;
        $root->self = $root;

        foreach ([false, true] as $flowCollections) {
            $dumper = new YamlDumper(new DumpingConfig(flowCollections: $flowCollections));
            $yaml = $dumper->dump($root);
            $parsed = (new YamlParser())->parse($yaml);

            self::assertSame($parsed, $parsed['self']);
            self::assertSame($parsed['first'], $parsed['second']);
            self::assertSame($parsed, $parsed['first']['parent']);
            self::assertSame('shared', $parsed['second']['name']);
        }
    }

    public function testValueDumpingPreservesIdentityAcrossManySharedReferences(): void
    {
        $shared = new \ArrayObject(['role' => 'worker']);
        $value = ['definition' => $shared];
        for ($index = 0; $index < 64; ++$index) {
            $value[sprintf('reference_%02d', $index)] = $shared;
        }

        $yaml = (new YamlDumper())->dump($value);
        $parsedGraph = (new YamlParser())->parseGraph($yaml)->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $parsedGraph);
        self::assertCount(65, $parsedGraph->pairs);
        $definition = $parsedGraph->pairs[0][1];
        self::assertInstanceOf(MappingNode::class, $definition);
        self::assertNotNull($definition->anchor());
        foreach (array_slice($parsedGraph->pairs, 1) as $pair) {
            self::assertInstanceOf(AliasNode::class, $pair[1]);
            self::assertSame($definition->anchor(), $pair[1]->name);
        }

        $parsedValue = (new YamlParser())->parse($yaml);
        foreach (array_keys($value) as $key) {
            self::assertSame($parsedValue['definition'], $parsedValue[$key]);
        }
    }

    public function testValueDocumentStreamDoesNotShareAnchorsAcrossDocuments(): void
    {
        $shared = new \ArrayObject(['name' => 'Ada']);
        $yaml = (new YamlDumper())->dumpDocuments([
            ['first' => $shared, 'second' => $shared],
            ['first' => $shared, 'second' => $shared],
        ]);

        self::assertSame(2, substr_count($yaml, '&yaml1'));
        self::assertSame(2, substr_count($yaml, '*yaml1'));
    }

    public function testValueDumpingRejectsRecursivePhpArrayIdentityExplicitly(): void
    {
        $recursive = [];
        $recursive['self'] = &$recursive;

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Shared or recursive PHP array identity cannot be represented');
        (new YamlDumper(new DumpingConfig(maxDepth: 8)))->dump($recursive);
    }

    public function testValueDumpingRejectsSharedPhpArrayIdentity(): void
    {
        $shared = ['value' => 'same'];
        $left = &$shared;
        $right = &$shared;
        $value = ['left' => &$left, 'right' => &$right];

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Shared or recursive PHP array identity cannot be represented');
        (new YamlDumper())->dump($value);
    }

    public function testMetadataPreservesEmptyAndNumericKeyedCollectionKinds(): void
    {
        $yaml = <<<'YAML'
emptyMapping: {}
emptySequence: []
numericMapping: {0: value}
nested:
  "key.with.dots": {}
YAML;
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse($yaml);
        $output = (new YamlDumper())->dumpWithMetadata($value, $parser->getMetadataProvider());
        $outputParser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $parsed = $outputParser->parse($output);

        self::assertStringContainsString('emptyMapping: {}', $output);
        self::assertStringContainsString('emptySequence: []', $output);
        self::assertStringContainsString('numericMapping:', $output);
        self::assertStringContainsString('key.with.dots: {}', $output);
        self::assertSame('mapping', $outputParser->getMetadataProvider()->getNodeKind(['emptyMapping']));
        self::assertSame('sequence', $outputParser->getMetadataProvider()->getNodeKind(['emptySequence']));
        self::assertSame('value', $parsed['numericMapping'][0]);
    }

    public function testMetadataDumpRequiresKindsForAmbiguousCollections(): void
    {
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(
                returnPlainArrays: true,
                preserveMetadata: true,
            ),
        );
        $value = $parser->parse('base: &base {}' . "\n" . 'copy: *base');
        $metadata = $parser->getMetadataProvider();

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Collection kind is unavailable or ambiguous');
        (new YamlDumper())->dumpWithMetadata($value, $metadata);
    }

    public function testMetadataDumpResolvesCollectionKindsThroughObjectAliases(): void
    {
        $yaml = <<<'YAML'
baseMapping: &baseMapping {}
copyMapping: *baseMapping
baseSequence: &baseSequence []
copySequence: *baseSequence
YAML;
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse($yaml);
        $metadata = $parser->getMetadataProvider();

        self::assertSame($value['baseMapping'], $value['copyMapping']);
        self::assertSame($value['baseSequence'], $value['copySequence']);
        self::assertSame('mapping', $metadata->getNodeKind(['baseMapping']));
        self::assertSame('baseMapping', $metadata->getMetadata(['baseMapping'])?->getAnchor());
        self::assertSame('baseMapping', $metadata->getMetadata(['copyMapping'])?->getAlias());
        self::assertSame('mapping', $metadata->getResolvedNodeKind(['copyMapping']));
        self::assertSame('sequence', $metadata->getResolvedNodeKind(['copySequence']));

        $output = (new YamlDumper())->dumpWithMetadata($value, $metadata);
        self::assertStringContainsString('baseMapping: &yaml1 {}', $output);
        self::assertStringContainsString('copyMapping: *yaml1', $output);
        self::assertStringContainsString('baseSequence: &yaml2 []', $output);
        self::assertStringContainsString('copySequence: *yaml2', $output);

        $roundTripParser = new YamlParser(config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true));
        $roundTrip = $roundTripParser->parse($output);
        self::assertSame('mapping', $roundTripParser->getMetadataProvider()->getResolvedNodeKind(['copyMapping']));
        self::assertSame('sequence', $roundTripParser->getMetadataProvider()->getResolvedNodeKind(['copySequence']));
        self::assertSame($roundTrip['baseMapping'], $roundTrip['copyMapping']);
        self::assertSame($roundTrip['baseSequence'], $roundTrip['copySequence']);
    }

    public function testMetadataDumpResolvesCollectionKindsThroughMergedEntries(): void
    {
        $yaml = <<<'YAML'
base: &base
  emptyMapping: {}
  emptySequence: []
target:
  <<: *base
YAML;
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse($yaml);
        $metadata = $parser->getMetadataProvider();

        self::assertSame('mapping', $metadata->getResolvedNodeKind(['target', 'emptyMapping']));
        self::assertSame('sequence', $metadata->getResolvedNodeKind(['target', 'emptySequence']));

        $output = (new YamlDumper())->dumpWithMetadata($value, $metadata);
        $roundTripParser = new YamlParser(config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true));
        $roundTripParser->parse($output);
        $roundTripMetadata = $roundTripParser->getMetadataProvider();
        self::assertSame('mapping', $roundTripMetadata->getResolvedNodeKind(['target', 'emptyMapping']));
        self::assertSame('sequence', $roundTripMetadata->getResolvedNodeKind(['target', 'emptySequence']));
    }

    public function testMetadataDumpPreservesAliasIdentityWhenSourceAnchorNamesAreAmbiguous(): void
    {
        $yaml = <<<'YAML'
first: &same {}
second: &same []
copy: *same
YAML;
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse($yaml);
        $metadata = $parser->getMetadataProvider();

        self::assertNull($metadata->getResolvedNodeKind(['copy']));

        $output = (new YamlDumper())->dumpWithMetadata($value, $metadata);
        $graph = (new YamlParser())->parseGraph($output);
        $root = $graph->documents[0]->root;

        self::assertInstanceOf(MappingNode::class, $root);
        self::assertInstanceOf(MappingNode::class, $root->pairs[0][1]);
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertInstanceOf(AliasNode::class, $root->pairs[2][1]);
        self::assertSame($root->pairs[0][1]->anchor(), $root->pairs[1][1]->name);
        self::assertSame($root->pairs[0][1]->anchor(), $root->pairs[2][1]->name);

        $roundTrip = (new YamlParser())->parse($output);
        self::assertSame($roundTrip['first'], $roundTrip['second']);
        self::assertSame($roundTrip['second'], $roundTrip['copy']);
    }

    public function testMetadataDumpRejectsDifferentOrMutatedValues(): void
    {
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse('items: {}');
        $metadata = $parser->getMetadataProvider();
        $dumper = new YamlDumper();

        try {
            $dumper->dumpWithMetadata(['items' => []], $metadata);
            self::fail('Expected unrelated value to be rejected.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('does not belong', $exception->getMessage());
        }

        $value['items']['added'] = [];
        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('does not belong');
        $dumper->dumpWithMetadata($value, $metadata);
    }

    public function testMetadataFloatSnapshotSurvivesPrecisionChangesAndRejectsMutation(): void
    {
        $precision = ini_get('serialize_precision');
        self::assertIsString($precision);
        try {
            self::assertNotFalse(ini_set('serialize_precision', '3'));
            $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
            $value = $parser->parse("number: 1.2345678901234567\nempty: {}\n");
            $metadata = $parser->getMetadataProvider();
            $dumper = new YamlDumper();

            self::assertNotFalse(ini_set('serialize_precision', '17'));
            $yaml = $dumper->dumpWithMetadata($value, $metadata);
            self::assertSame(pack('d', $value['number']), pack('d', (new YamlParser())->parse($yaml)['number']));

            self::assertNotFalse(ini_set('serialize_precision', '3'));
            $value['number'] = 1.234567890123456;
            try {
                $dumper->dumpWithMetadata($value, $metadata);
                self::fail('A float mutation must invalidate its metadata snapshot.');
            } catch (YamlDumperException $exception) {
                self::assertStringContainsString('does not belong', $exception->getMessage());
            }
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testMetadataSnapshotDetectsMutationBeforeProviderIsRequested(): void
    {
        $parser = new YamlParser(
            config: new \MaxBeckers\YamlParser\Config\ParsingConfig(preserveMetadata: true),
        );
        $value = $parser->parse('items: {}');
        $value['added'] = [];
        $metadata = $parser->getMetadataProvider();

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('does not belong');
        (new YamlDumper())->dumpWithMetadata($value, $metadata);
    }

    public function testFlowModeRendersNestedCollectionsInline(): void
    {
        $dumper = new YamlDumper(new DumpingConfig(flowCollections: true));

        self::assertSame("{items: [1, 2], enabled: true}\n", $dumper->dump([
            'items' => [1, 2],
            'enabled' => true,
        ]));
    }

    public function testFlowModeQuotesFlowIndicatorsInsideStrings(): void
    {
        $dumper = new YamlDumper(new DumpingConfig(flowCollections: true));

        self::assertSame("['a,b', 'a:b', '[value]']\n", $dumper->dump(['a,b', 'a:b', '[value]']));
        self::assertSame("{'a,b': 'a:b'}\n", $dumper->dump(['a,b' => 'a:b']));
    }

    public function testScalarStringsRoundTripInKeysAndValuesAcrossSchemasAndCollectionStyles(): void
    {
        $values = [
            '', ' ', 'plain', 'null', 'NULL', '~', 'true', 'false', 'yes', 'No', 'on', 'OFF',
            '0', '-0', '01', '0o17', '0xFF', '1e3', '.inf', '.NaN', '12:30', '2024-01-02',
            '---', '...', '<<', '-', '?', ':', '#', '!', '&', '*', '{', '}', '[', ']', ',',
            '|', '>', '@', '`', "'", '"', '%', 'a:b', 'a: b', 'a#b', 'a #b', 'a,b', 'a?b',
            'a[b]', 'a{b}', "a'b", 'a"b', "line\nbreak", "tab\tinside", "\u{0085}", "\u{2028}",
            "\u{2029}", "\u{FEFF}text", 'café', 'emoji 😀',
        ];
        $parser = new YamlParser(preferPlainArrays: true);

        foreach ([Version::VERSION_1_1, Version::VERSION_1_2] as $version) {
            foreach ([false, true] as $flow) {
                $dumper = new YamlDumper(new DumpingConfig(version: $version, flowCollections: $flow));
                $directive = $version === Version::VERSION_1_1 ? "%YAML 1.1\n---\n" : '';
                foreach ($values as $value) {
                    $key = 'key' . $value;
                    $expected = [$key => $value];
                    $yaml = $directive . $dumper->dump($expected);
                    self::assertSame($expected, $parser->parse($yaml), sprintf(
                        'version=%s flow=%s value=%s yaml=%s',
                        $version->value,
                        $flow ? 'true' : 'false',
                        var_export($value, true),
                        var_export($yaml, true),
                    ));

                    $node = new MappingNode([[new ScalarNode($value), new ScalarNode($value)]]);
                    $yaml = $directive . $dumper->dumpNode($node);
                    $root = $parser->parseGraph($yaml)->documents[0]->root;
                    self::assertInstanceOf(MappingNode::class, $root);
                    self::assertInstanceOf(ScalarNode::class, $root->pairs[0][0]);
                    self::assertInstanceOf(ScalarNode::class, $root->pairs[0][1]);
                    self::assertSame($value, $root->pairs[0][0]->value, "key in {$yaml}");
                    self::assertSame($value, $root->pairs[0][1]->value, "value in {$yaml}");
                }
            }
        }
    }

    public function testQuotesScalarsThatWouldBeParsedAsStructureOrBom(): void
    {
        $values = ['terminalColon' => 'value:', 'bom' => "\u{FEFF}content"];
        $yaml = (new YamlDumper())->dump($values);
        $parsed = (new YamlParser(preferPlainArrays: true))->parse($yaml);

        self::assertSame($values, $parsed);
        self::assertStringContainsString("terminalColon: 'value:'", $yaml);
    }

    public function testDumpDocumentsKeepsStreamDistinctFromRootSequence(): void
    {
        $dumper = new YamlDumper();
        $stream = $dumper->dumpDocuments([['item'], null]);

        self::assertSame("---\n- item\n---\nnull\n", $stream);
        self::assertSame([['item'], null], (new YamlParser(preferPlainArrays: true))->parse($stream));
        self::assertSame("-\n  - item\n- null\n", $dumper->dump([['item'], null]));
        self::assertSame('', $dumper->dumpDocuments([]));
    }

    public function testEmptyStreamIsDistinctFromOneNullDocument(): void
    {
        $dumper = new YamlDumper();

        self::assertSame('', $dumper->dumpStream(new StreamNode([])));
        self::assertSame("null\n", $dumper->dumpStream(
            new StreamNode([new DocumentNode(new ScalarNode(null))]),
        ));
        self::assertSame([], (new YamlParser(preferPlainArrays: true))->parse('', stripWrapperOnSingleItem: false));
        self::assertSame(
            [null],
            (new YamlParser(preferPlainArrays: true))->parse("---\nnull\n", stripWrapperOnSingleItem: false),
        );
    }

    public function testDocumentMarkerOptionsApplyToSingleDocument(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withDocumentMarkers(true, true)
            ->build();

        self::assertSame("---\nvalue\n...\n", (new YamlDumper($config))->dump('value'));
    }

    public function testRejectsUnsupportedTypes(): void
    {
        $dumper = new YamlDumper();
        $resource = fopen('php://memory', 'r');
        self::assertIsResource($resource);
        try {
            $this->expectException(YamlDumperException::class);
            $dumper->dump($resource);
        } finally {
            fclose($resource);
        }
    }

    public function testEmitsNonUtf8BytesAsBinaryAndRoundTripsThem(): void
    {
        $binary = "\x00\xFF\x81binary";
        $dumper = new YamlDumper();
        $parser = new YamlParser(preferPlainArrays: true);

        self::assertSame('!!binary ' . base64_encode($binary) . "\n", $dumper->dump($binary));
        self::assertSame($binary, $parser->parse($dumper->dump($binary)));
        self::assertSame(
            '!!binary ' . base64_encode($binary) . "\n",
            $dumper->dumpNode(new ScalarNode($binary)),
        );
        self::assertSame(
            $binary,
            $parser->parse($dumper->dumpNode(new ScalarNode($binary, '!!binary'))),
        );
        $binaryKeyValue = [$binary => 'value'];
        $binaryKeyYaml = $dumper->dump($binaryKeyValue);
        self::assertSame('!!binary ' . base64_encode($binary) . ": value\n", $binaryKeyYaml);
        self::assertSame([$binary => 'value'], $parser->parse($binaryKeyYaml));

        $rootGraph = (new YamlParser())->parseGraph($binaryKeyYaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $rootGraph);
        self::assertSame('!!binary', $rootGraph->pairs[0][0]->tag());
        self::assertSame(base64_encode($binary), $rootGraph->pairs[0][0]->value);

        $nestedKeyYaml = "outer:\n  " . '!!binary ' . base64_encode($binary) . ": value\n";
        $nested = $parser->parse($nestedKeyYaml);
        self::assertSame([$binary => 'value'], $nested['outer']);
    }

    public function testEmitsAndParsesBinaryMappingKeysInFlowMode(): void
    {
        $binary = "\x00\xFF";
        $config = new DumpingConfig(flowCollections: true);
        $dumper = new YamlDumper($config);
        $parser = new YamlParser(preferPlainArrays: true);
        $value = [$binary => 'value'];
        $yaml = $dumper->dump($value);

        self::assertSame('{!!binary AP8=: value}' . "\n", $yaml);
        self::assertSame($value, $parser->parse($yaml));
        self::assertSame(
            '{outer: {!!binary AP8=: value}}' . "\n",
            $dumper->dump(['outer' => $value]),
        );
        self::assertSame(
            ['outer' => $value],
            $parser->parse($dumper->dump(['outer' => $value])),
        );
    }

    public function testRejectsNonUtf8ValuesWithIncompatibleGraphTagsOrStyles(): void
    {
        $dumper = new YamlDumper();

        try {
            $dumper->dumpNode(new ScalarNode("\xFF", '!!str'));
            self::fail('Expected a non-binary tag on byte data to be rejected.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('require the !!binary tag', $exception->getMessage());
        }

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Binary scalar values require plain style');
        $dumper->dumpNode(new ScalarNode("\xFF", style: 'double'));
    }

    public function testRejectsValuesPastConfiguredDepth(): void
    {
        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('Maximum dumping depth of 1');
        (new YamlDumper(new DumpingConfig(maxDepth: 1)))->dump(['outer' => ['inner' => 'value']]);
    }

    public function testRejectsGraphNodesPastConfiguredDepthAndRecoversForNextDump(): void
    {
        $dumper = new YamlDumper(new DumpingConfig(maxDepth: 1));
        $tooDeep = new SequenceNode([new SequenceNode([new ScalarNode('value')])]);

        try {
            $dumper->dumpNode($tooDeep);
            self::fail('Expected nested graph to exceed the configured depth.');
        } catch (YamlDumperException $exception) {
            self::assertStringContainsString('Maximum dumping depth of 1 exceeded at $[0][0]', $exception->getMessage());
        }

        self::assertSame("value\n", $dumper->dumpNode(new ScalarNode('value')));
    }

    public function testDumpAfterUnsupportedValueDoesNotReusePreviousGraphState(): void
    {
        $dumper = new YamlDumper();
        $resource = fopen('php://memory', 'r');
        self::assertIsResource($resource);

        try {
            $dumper->dump($resource);
            self::fail('Expected resource serialization to fail.');
        } catch (YamlDumperException) {
            self::assertSame("after-error\n", $dumper->dump('after-error'));
        } finally {
            fclose($resource);
        }
    }

    public function testRepeatedSharedObjectDumpsRemainDeterministicAfterFailure(): void
    {
        $dumper = new YamlDumper();
        $shared = new \ArrayObject(['role' => 'worker']);
        $value = ['first' => $shared, 'second' => $shared];
        $expected = "first: &yaml1\n  role: worker\nsecond: *yaml1\n";

        self::assertSame($expected, $dumper->dump($value));
        self::assertSame($expected, $dumper->dump($value));

        $resource = fopen('php://memory', 'r');
        self::assertIsResource($resource);
        try {
            $dumper->dump($resource);
            self::fail('Expected resource serialization to fail.');
        } catch (YamlDumperException) {
            self::assertSame($expected, $dumper->dump($value));
        } finally {
            fclose($resource);
        }
    }

    public function testDumpingConfigValidatesOptions(): void
    {
        try {
            new DumpingConfig(indent: 0);
            self::fail('Expected invalid indentation to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('indent must be between 1 and 10.', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        DumpingConfigBuilder::create()->withMaxDepth(0)->build();
    }
}
