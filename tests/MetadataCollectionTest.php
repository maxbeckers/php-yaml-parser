<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\TestCase;

final class MetadataCollectionTest extends TestCase
{
    public function testParserCollectsAccurateLineAndColumnMetadata(): void
    {
        $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
        $parser->parse("name: Jane\nitems:\n  - one\n");

        $provider = $parser->getMetadataProvider();

        self::assertSame(1, $provider->getKeyMetadata('name')?->getLine());
        self::assertSame(0, $provider->getKeyMetadata('name')?->getColumn());
        self::assertSame(1, $provider->getMetadata('name')?->getLine());
        self::assertSame(6, $provider->getMetadata('name')?->getColumn());
        self::assertSame(2, $provider->getKeyMetadata('items')?->getLine());
        self::assertSame(4, $provider->getMetadata('items.0')?->getColumn());
    }

    public function testColumnsAfterLongLinesAndCrLfRemainAccurate(): void
    {
        $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
        $padding = str_repeat('x', 50000);
        $value = $parser->parsePlainArray("long: {$padding}\r\nitems:\r\n  - key: value\r\n");
        $provider = $parser->getMetadataProvider();

        self::assertSame($padding, $value['long']);
        self::assertSame('value', $value['items'][0]['key']);
        self::assertSame(3, $provider->getKeyMetadata('items.0.key')?->getLine());
        self::assertSame(4, $provider->getKeyMetadata('items.0.key')?->getColumn());
        self::assertSame(9, $provider->getMetadata('items.0.key')?->getColumn());
    }

    public function testColumnsOnLongLinesAndAtEndOfInputRemainAccurate(): void
    {
        $key = str_repeat('k', 512);
        $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
        $value = $parser->parsePlainArray("root:\n  {$key}: value\nnext: end");
        $provider = $parser->getMetadataProvider();

        self::assertSame('value', $value['root'][$key]);
        self::assertSame(2, $provider->getKeyMetadata(['root', $key])?->getColumn());
        self::assertSame(516, $provider->getMetadata(['root', $key])?->getColumn());
        self::assertSame(0, $provider->getKeyMetadata('next')?->getColumn());
        self::assertSame(6, $provider->getMetadata('next')?->getColumn());
    }

    public function testMetadataSurvivesTagAnchorAndMergeResolverPasses(): void
    {
        $yaml = "base: &base\n  role: admin\ntagged: !!str 42\nmerged:\n  <<: *base\n";

        $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
        $value = $parser->parse($yaml);

        $provider = $parser->getMetadataProvider();

        self::assertSame('base', $provider->getMetadata('base')?->getAnchor());
        self::assertSame('!!str', $provider->getMetadata('tagged')?->getTag());
        self::assertSame('42', $value['tagged']);
        self::assertSame('admin', $value['merged']['role']);
    }

    public function testMetadataWrapperKindsMatchZeroSingleAndMultipleDocuments(): void
    {
        foreach ([false, true] as $returnPlainArrays) {
            $config = new ParsingConfig(
                returnPlainArrays: $returnPlainArrays,
                preserveMetadata: true,
            );

            $emptyParser = new YamlParser(config: $config);
            $emptyValue = $emptyParser->parse('');
            self::assertSame('sequence', $emptyParser->getMetadataProvider()->getNodeKind());
            self::assertSame([], $returnPlainArrays ? $emptyValue : $emptyValue->getArrayCopy());

            $singleParser = new YamlParser(config: $config);
            $singleValue = $singleParser->parse("---\nempty: {}\n", stripWrapperOnSingleItem: true);
            $singleMetadata = $singleParser->getMetadataProvider(stripWrapperOnSingleItem: true);
            self::assertSame('mapping', $singleMetadata->getNodeKind());
            self::assertSame('mapping', $singleMetadata->getNodeKind('empty'));
            self::assertSame(
                "empty: {}\n",
                (new YamlDumper())->dumpWithMetadata($singleValue, $singleMetadata),
            );

            $wrappedParser = new YamlParser(config: $config);
            $wrappedValue = $wrappedParser->parse("---\nempty: {}\n", stripWrapperOnSingleItem: false);
            $wrappedMetadata = $wrappedParser->getMetadataProvider(stripWrapperOnSingleItem: false);
            self::assertSame('sequence', $wrappedMetadata->getNodeKind());
            self::assertSame('mapping', $wrappedMetadata->getNodeKind([0]));
            self::assertSame('mapping', $wrappedMetadata->getNodeKind([0, 'empty']));
            self::assertNotNull($wrappedValue);

            $multipleParser = new YamlParser(config: $config);
            $multipleParser->parse("---\nfirst: {}\n---\nsecond: []\n");
            $multipleMetadata = $multipleParser->getMetadataProvider(stripWrapperOnSingleItem: false);
            self::assertSame('sequence', $multipleMetadata->getNodeKind());
            self::assertSame('mapping', $multipleMetadata->getNodeKind([0]));
            self::assertSame('mapping', $multipleMetadata->getNodeKind([1]));
            self::assertSame('mapping', $multipleMetadata->getNodeKind([0, 'first']));
            self::assertSame('sequence', $multipleMetadata->getNodeKind([1, 'second']));
        }
    }
}
