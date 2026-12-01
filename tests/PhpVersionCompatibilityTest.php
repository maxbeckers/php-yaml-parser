<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\Exception\LexerException;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Tag\CustomTagHandler;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum CompatibilityTagValue
{
    case Example;
}

final class PhpVersionCompatibilityTest extends TestCase
{
    #[DataProvider('nullMappingKeys')]
    public function testNullKeysInValueAndGraphModes(string $yaml, string $valueKey, int $pairIndex): void
    {
        foreach ([false, true] as $plainArrays) {
            $parser = new YamlParser(config: new ParsingConfig(
                returnPlainArrays: $plainArrays,
                preserveMetadata: true,
            ));
            $value = $parser->parse($yaml);
            self::assertSame('value', $value[$valueKey]);
            self::assertNotNull($parser->getMetadataProvider()->getKeyMetadata([$valueKey]));
        }

        $root = (new YamlParser())->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $root);
        $key = $root->pairs[$pairIndex][0];
        self::assertInstanceOf(ScalarNode::class, $key);
        self::assertNull($key->value);
    }

    public static function nullMappingKeys(): iterable
    {
        yield 'explicit block' => ["? null\n: value\n", '', 0];
        yield 'tagged block' => ["first: one\n!!null null: value\n", '', 1];
        yield 'empty explicit block' => ["?\n: value\n", '', 0];
        yield 'tagged flow' => ["{!!null 'null': value}", '', 0];
        yield 'tagged flow plain' => ['{!!null null: value}', 'null', 0];
    }

    public function testAliasAndEmptyStringKeysKeepTheirRepresentations(): void
    {
        $yaml = "anchor: &n null\n*n: value\n\"\": empty\n";
        $parser = new YamlParser(config: new ParsingConfig(returnPlainArrays: true, preserveMetadata: true));
        self::assertSame(['anchor' => null, 'null' => 'value', '' => 'empty'], $parser->parse($yaml));
        self::assertNotNull($parser->getMetadataProvider()->getKeyMetadata(['null']));
        self::assertNotNull($parser->getMetadataProvider()->getKeyMetadata(['']));

        $root = $parser->parseGraph($yaml)->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $root);
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][0]);
        self::assertSame('n', $root->pairs[1][0]->name);
        self::assertSame('', $root->pairs[2][0]->value);
    }

    #[DataProvider('rawFormFeeds')]
    public function testStrictParserRejectsRawFormFeed(string $yaml): void
    {
        foreach ([false, true] as $graph) {
            try {
                $parser = new YamlParser();
                $graph ? $parser->parseGraph($yaml) : $parser->parse($yaml);
                self::fail('Raw form feed must be rejected.');
            } catch (LexerException $exception) {
                self::assertStringContainsString('form feed', $exception->getMessage());
            }
        }
    }

    public static function rawFormFeeds(): iterable
    {
        yield 'document boundary' => ["\x0C---\nvalue\n"];
        yield 'plain scalar' => ["value\x0C\n"];
        yield 'plain key' => ["key\x0C: value\n"];
        yield 'quoted scalar' => ["\"value\x0C\"\n"];
        yield 'block scalar' => ["|\n  value\x0C\n"];
        yield 'comment' => ["value # comment\x0C\n"];
    }

    public function testEscapedFormFeedRoundTrips(): void
    {
        $value = ["\x0Ckey" => "value\x0C"];
        $yaml = (new YamlDumper())->dump($value);
        self::assertStringContainsString('\\f', $yaml);
        self::assertSame($value, (new YamlParser(preferPlainArrays: true))->parse($yaml));
        $scalarYaml = (new YamlDumper())->dumpNode(new ScalarNode("value\x0C", style: Style::SINGLE));
        self::assertStringContainsString('\\f', $scalarYaml);
        self::assertSame("value\x0C", (new YamlParser())->parse($scalarYaml));
    }

    public function testNonStrictParserPreservesRawFormFeed(): void
    {
        $parser = new YamlParser(config: new ParsingConfig(strictMode: false, returnPlainArrays: true));
        self::assertSame("value\x0C", $parser->parse("value\x0C"));
        self::assertSame(['key' => "value\x0C"], $parser->parse("{key: value\x0C}"));
    }

    public function testTagHandlerCanReturnEnumWithoutWrappingIt(): void
    {
        foreach ([false, true] as $plainArrays) {
            $parser = new YamlParser(preferPlainArrays: $plainArrays);
            $parser->getTagRegistry()->register(new CustomTagHandler(
                '!enum',
                static fn (mixed $value): CompatibilityTagValue => CompatibilityTagValue::Example,
            ));
            self::assertSame(CompatibilityTagValue::Example, $parser->parse('!enum value'));
            self::assertSame(CompatibilityTagValue::Example, $parser->parse('key: !enum value')['key']);
        }
    }
}
