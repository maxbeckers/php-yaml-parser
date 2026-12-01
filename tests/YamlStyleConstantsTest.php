<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Attribute\YamlStyle;
use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class YamlStyleConstantsTest extends TestCase
{
    public function testConstantValues(): void
    {
        self::assertSame(
            ['auto', 'plain', 'single', 'double', 'literal', 'folded', 'block', 'flow'],
            Style::ALL,
        );
        self::assertSame(['auto', 'plain', 'single', 'double', 'literal', 'folded'], Style::SCALAR);
        self::assertSame(['auto', 'block', 'flow'], Style::COLLECTION);
        self::assertSame(['literal', 'folded'], Style::BLOCK_SCALAR);
        self::assertSame(['auto', 'strip', 'clip', 'keep'], Chomping::ALL);
    }

    public function testConstantsWorkInNodesAndAttributes(): void
    {
        foreach (Style::ALL as $style) {
            self::assertSame($style, (new YamlStyle($style))->style);
        }
        foreach (Style::SCALAR as $style) {
            self::assertSame($style, (new ScalarNode('value', style: $style))->style);
        }
        foreach (Style::COLLECTION as $style) {
            self::assertSame($style, (new SequenceNode([], style: $style))->style);
            self::assertSame($style, (new MappingNode([], style: $style))->style);
        }
        foreach (Style::BLOCK_SCALAR as $style) {
            foreach (Chomping::ALL as $chomping) {
                self::assertSame($chomping, (new YamlStyle($style, $chomping))->chomping);
                self::assertSame($chomping, (new ScalarNode('value', style: $style, chomping: $chomping))->chomping);
            }
        }
    }

    public function testLegacyStringsRemainSupported(): void
    {
        self::assertSame('keep', (new YamlStyle('literal', 'keep'))->chomping);
        self::assertSame('folded', (new ScalarNode('value', style: 'folded', chomping: 'strip'))->style);
        self::assertSame('flow', (new SequenceNode([], style: 'flow'))->style);
        self::assertSame('block', (new MappingNode([], style: 'block'))->style);
    }

    #[DataProvider('invalidStyles')]
    public function testInvalidStylesAreRejected(callable $construct): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $construct();
    }

    public static function invalidStyles(): iterable
    {
        yield 'attribute unknown style' => [static fn () => new YamlStyle('invalid')];
        yield 'attribute unknown chomping' => [static fn () => new YamlStyle(Style::LITERAL, 'invalid')];
        yield 'attribute incompatible chomping' => [static fn () => new YamlStyle(Style::FLOW, Chomping::KEEP)];
        yield 'scalar collection style' => [static fn () => new ScalarNode('value', style: Style::BLOCK)];
        yield 'scalar unknown chomping' => [static fn () => new ScalarNode('value', style: Style::LITERAL, chomping: 'invalid')];
        yield 'scalar incompatible chomping' => [static fn () => new ScalarNode('value', style: Style::PLAIN, chomping: Chomping::KEEP)];
        yield 'sequence scalar style' => [static fn () => new SequenceNode([], style: Style::SINGLE)];
        yield 'mapping scalar style' => [static fn () => new MappingNode([], style: Style::FOLDED)];
    }
}
