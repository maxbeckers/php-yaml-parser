<?php

namespace MaxBeckers\YamlParser\Tests;

use MaxBeckers\YamlParser\Attribute\YamlIgnore;
use MaxBeckers\YamlParser\Attribute\YamlName;
use MaxBeckers\YamlParser\Attribute\YamlStyle;
use MaxBeckers\YamlParser\Attribute\YamlTag;
use MaxBeckers\YamlParser\Config\DumpingConfigBuilder;
use MaxBeckers\YamlParser\Exception\YamlDumperException;
use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\Node\SequenceNode;
use MaxBeckers\YamlParser\Tests\Support\BackedHookEntity;
use MaxBeckers\YamlParser\Tests\Support\IgnoredHookEntity;
use MaxBeckers\YamlParser\Tests\Support\SetHookEntity;
use MaxBeckers\YamlParser\Tests\Support\VirtualHookEntity;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\TestCase;

#[YamlTag('!person')]
#[YamlStyle(Style::FLOW)]
#[\AllowDynamicProperties]
final class YamlEntitySerializationPerson
{
    #[YamlName('display-name')]
    #[YamlStyle(Style::DOUBLE)]
    public string $name = 'Alice';

    #[YamlTag('!!str')]
    public string $status = 'ready';

    #[YamlIgnore]
    public string $secret = 'not emitted';

    public string $uninitialized;

    public static string $staticValue = 'not emitted';

    private string $privateValue = 'not emitted';

    protected string $protectedValue = 'not emitted';

    public function getPassword(): never
    {
        throw new \LogicException('Entity serialization must not call getters.');
    }
}

final class YamlEntitySerializationCycle
{
    public ?self $self = null;

    public ?self $second = null;
}

final class YamlEntitySerializationCollision
{
    #[YamlName('duplicate')]
    public string $first = 'first';

    #[YamlName('duplicate')]
    public string $second = 'second';
}

final class YamlEntitySerializationInvalidStyle
{
    #[YamlStyle(Style::FLOW)]
    public string $value = 'scalar';
}

#[YamlTag('not a valid tag')]
final class YamlEntitySerializationInvalidTag
{
    public string $value = 'value';
}

final class YamlEntitySerializationUnregistered
{
    public string $value = 'value';
}

class YamlEntitySerializationBase
{
    #[YamlName('base-name')]
    public string $name = 'inherited';
}

final class YamlEntitySerializationChild extends YamlEntitySerializationBase
{
    public int $version = 2;
}

final class YamlEntitySerializationOverride extends YamlEntitySerializationBase
{
    public string $name = 'overridden';
}

final class YamlEntitySerializationCollectionProperty
{
    #[YamlTag('!!seq')]
    #[YamlStyle(Style::FLOW)]
    public array $items = ['one', 'two'];
}

final class YamlEntitySerializationBlockScalar
{
    #[YamlStyle(Style::LITERAL, Chomping::KEEP)]
    public string $text = "first line\nsecond line\n\n";
}

#[\AllowDynamicProperties]
final class YamlEntitySerializationOptionalProperty
{
    #[YamlName('renamed')]
    public string $optional;

    public string $required = 'present';
}

final class YamlEntitySerializationUninitializedCollision
{
    #[YamlName('duplicate')]
    public string $first;

    #[YamlName('duplicate')]
    public string $second = 'second';
}

final class YamlEntitySerializationTest extends TestCase
{
    public function testSerializesOnlyRegisteredInitializedPublicPropertiesAndAttributes(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationPerson::class)
            ->build();
        $person = new YamlEntitySerializationPerson();
        $person->extra = 'dynamic';
        $yaml = (new YamlDumper($config))->dump($person);

        self::assertSame("!person {display-name: \"Alice\", status: !!str ready, extra: dynamic}\n", $yaml);

        $graph = (new YamlParser())->parseGraph($yaml);
        $person = $graph->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $person);
        self::assertSame('!person', $person->tag());
        self::assertSame('display-name', $person->pairs[0][0]->value);
        self::assertInstanceOf(ScalarNode::class, $person->pairs[0][1]);
        self::assertSame('!!str', $person->pairs[1][1]->tag());
    }

    public function testRejectsUnregisteredObjects(): void
    {
        $this->expectException(YamlDumperException::class);
        (new YamlDumper())->dump(new YamlEntitySerializationUnregistered());
    }

    public function testRejectsDateTimeEvenWhenExplicitlyRegistered(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(\DateTimeImmutable::class)
            ->build();

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage('DateTimeInterface require an explicit dumper-side handler');
        (new YamlDumper($config))->dump(new \DateTimeImmutable('2026-11-30T00:00:00+00:00'));
    }

    public function testRejectsHookedPropertiesWithoutCallingGetters(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks require PHP 8.4.');
        }
        require_once __DIR__ . '/Support/PropertyHookEntities.php84';
        BackedHookEntity::$calls = 0;
        VirtualHookEntity::$calls = 0;

        $config = DumpingConfigBuilder::create()
            ->withEntityClass(BackedHookEntity::class)
            ->withEntityClass(VirtualHookEntity::class)
            ->withEntityClass(SetHookEntity::class)
            ->build();
        $dumper = new YamlDumper($config);
        foreach ([new BackedHookEntity(), new VirtualHookEntity(), new SetHookEntity()] as $entity) {
            foreach ([false, true] as $stream) {
                try {
                    if ($stream) {
                        $dumper->dumpDocuments(['first', $entity]);
                    } else {
                        $dumper->dump(['nested' => $entity]);
                    }
                    self::fail('Hooked properties must be rejected.');
                } catch (YamlDumperException $exception) {
                    self::assertStringContainsString('Hooked property ' . $entity::class . '::$value', $exception->getMessage());
                }
            }
        }
        self::assertSame(0, BackedHookEntity::$calls);
        self::assertSame(0, VirtualHookEntity::$calls);
        self::assertSame("after-error\n", $dumper->dump('after-error'));
    }

    public function testIgnoredPropertyHooksAndDynamicPropertiesDoNotCallGetters(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks require PHP 8.4.');
        }
        require_once __DIR__ . '/Support/PropertyHookEntities.php84';
        IgnoredHookEntity::$calls = 0;
        $entity = new IgnoredHookEntity();
        $entity->extra = 'dynamic';
        $config = DumpingConfigBuilder::create()->withEntityClass(IgnoredHookEntity::class)->build();
        $dumper = new YamlDumper($config);

        self::assertSame("visible: visible\nextra: dynamic\n", $dumper->dump($entity));
        self::assertSame("---\nvisible: visible\nextra: dynamic\n---\nvisible: visible\nextra: dynamic\n", $dumper->dumpDocuments([$entity, $entity]));
        self::assertSame(0, IgnoredHookEntity::$calls);
    }

    public function testChecksPropertyInitializationForEachEntityAndDump(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationOptionalProperty::class)
            ->build();
        $dumper = new YamlDumper($config);
        $unset = new YamlEntitySerializationOptionalProperty();
        $set = new YamlEntitySerializationOptionalProperty();
        $set->optional = 'initialized';

        self::assertSame("required: present\n", $dumper->dump($unset));
        self::assertSame("renamed: initialized\nrequired: present\n", $dumper->dump($set));
        self::assertSame("required: present\n", $dumper->dump($unset));
        self::assertSame(
            "-\n  required: present\n-\n  renamed: initialized\n  required: present\n",
            $dumper->dump([$unset, $set]),
        );
        $freshDumper = new YamlDumper($config);
        self::assertSame(
            "---\nrenamed: initialized\nrequired: present\n---\nrequired: present\n",
            $freshDumper->dumpDocuments([$set, $unset]),
        );

        unset($set->optional);
        $unset->optional = 'later';
        self::assertSame("required: present\n", $dumper->dump($set));
        self::assertSame("renamed: later\nrequired: present\n", $dumper->dump($unset));
    }

    public function testNumericObjectPropertiesRemainStringKeysWithRegisteredEntities(): void
    {
        $object = new \stdClass();
        $object->{'0'} = 'zero';
        $object->{'-1'} = 'negative';
        $entity = new YamlEntitySerializationOptionalProperty();
        $entity->{'2'} = $object;
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationOptionalProperty::class)
            ->build();
        $parser = new YamlParser();

        foreach ([$entity, [$object, $entity]] as $value) {
            $yaml = (new YamlDumper($config))->dump($value);
            $root = $parser->parseGraph($yaml)->documents[0]->root;
            $anchor = null;
            if ($root instanceof SequenceNode) {
                self::assertInstanceOf(MappingNode::class, $root->items[0]);
                self::assertSame('0', $root->items[0]->pairs[0][0]->value);
                $anchor = $root->items[0]->anchor();
                $root = $root->items[1];
            }
            self::assertInstanceOf(MappingNode::class, $root);
            self::assertSame('2', $root->pairs[1][0]->value);
            $child = $root->pairs[1][1];
            if ($value !== $entity) {
                self::assertInstanceOf(AliasNode::class, $child);
                self::assertNotNull($anchor);
                self::assertSame($anchor, $child->name);
            } else {
                self::assertInstanceOf(MappingNode::class, $child);
                self::assertSame('0', $child->pairs[0][0]->value);
                self::assertSame('-1', $child->pairs[1][0]->value);
            }
        }
    }

    public function testDetectsDynamicNameCollisionOnlyWhenDeclaredPropertyIsInitialized(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationOptionalProperty::class)
            ->build();
        $dumper = new YamlDumper($config);
        $entity = new YamlEntitySerializationOptionalProperty();
        $entity->renamed = 'dynamic';
        self::assertSame("required: present\nrenamed: dynamic\n", $dumper->dump($entity));

        $entity->optional = 'declared';
        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage("Duplicate YAML property name 'renamed'");
        $dumper->dump($entity);
    }

    public function testRejectsDuplicateDeclaredNamesEvenWhenPropertyIsUninitialized(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationUninitializedCollision::class)
            ->build();

        $this->expectException(YamlDumperException::class);
        $this->expectExceptionMessage("Duplicate YAML property name 'duplicate'");
        (new YamlDumper($config))->dump(new YamlEntitySerializationUninitializedCollision());
    }

    public function testPreservesMutualCyclesAndSharedIdentityInRegisteredEntities(): void
    {
        $entity = new YamlEntitySerializationCycle();
        $child = new YamlEntitySerializationCycle();
        $entity->self = $child;
        $entity->second = $child;
        $child->self = $entity;
        $child->second = $child;
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationCycle::class)
            ->build();

        $yaml = (new YamlDumper($config))->dump($entity);
        self::assertSame(
            "&yamlEntity1\nself: &yamlEntity2\n  self: *yamlEntity1\n  second: *yamlEntity2\nsecond: *yamlEntity2\n",
            $yaml,
        );

        $graph = (new YamlParser())->parseGraph($yaml);
        $root = $graph->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $root);
        self::assertSame('yamlEntity1', $root->anchor());
        self::assertInstanceOf(MappingNode::class, $root->pairs[0][1]);
        $childNode = $root->pairs[0][1];
        self::assertSame('yamlEntity2', $childNode->anchor());
        self::assertInstanceOf(AliasNode::class, $childNode->pairs[0][1]);
        self::assertSame('yamlEntity1', $childNode->pairs[0][1]->name);
        self::assertInstanceOf(AliasNode::class, $childNode->pairs[1][1]);
        self::assertSame('yamlEntity2', $childNode->pairs[1][1]->name);
        self::assertInstanceOf(AliasNode::class, $root->pairs[1][1]);
        self::assertSame('yamlEntity2', $root->pairs[1][1]->name);
    }

    public function testPreservesSharedEntityChildIdentity(): void
    {
        $shared = new YamlEntitySerializationCycle();
        $root = new YamlEntitySerializationCycle();
        $root->self = $shared;
        $root->second = $shared;

        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationCycle::class)
            ->build();
        $yaml = (new YamlDumper($config))->dump($root);

        self::assertStringContainsString('&yamlEntity1', $yaml);
        self::assertStringContainsString('*yamlEntity1', $yaml);
        $graph = (new YamlParser())->parseGraph($yaml);
        $mapping = $graph->documents[0]->root;
        self::assertInstanceOf(MappingNode::class, $mapping);
        self::assertInstanceOf(MappingNode::class, $mapping->pairs[0][1]);
        self::assertInstanceOf(AliasNode::class, $mapping->pairs[1][1]);
        self::assertSame('yamlEntity1', $mapping->pairs[1][1]->name);
    }

    public function testSerializesInheritedPropertiesAndPropertyCollectionAttributes(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationChild::class)
            ->withEntityClass(YamlEntitySerializationOverride::class)
            ->withEntityClass(YamlEntitySerializationCollectionProperty::class)
            ->build();
        $dumper = new YamlDumper($config);

        self::assertSame(
            "base-name: inherited\nversion: 2\n",
            $dumper->dump(new YamlEntitySerializationChild()),
        );
        self::assertSame(
            "name: overridden\n",
            $dumper->dump(new YamlEntitySerializationOverride()),
        );
        self::assertSame(
            "items: !!seq [one, two]\n",
            $dumper->dump(new YamlEntitySerializationCollectionProperty()),
        );

        $sequence = (new YamlParser())->parseGraph(
            $dumper->dump(new YamlEntitySerializationCollectionProperty()),
        )->documents[0]->root->pairs[0][1];
        self::assertInstanceOf(SequenceNode::class, $sequence);
        self::assertSame('!!seq', $sequence->tag());
    }

    public function testSerializesBlockScalarStyleAndChompingAttributes(): void
    {
        $yaml = (new YamlDumper((new DumpingConfigBuilder())->withEntityClass(YamlEntitySerializationBlockScalar::class)->build()))
            ->dump(new YamlEntitySerializationBlockScalar());

        self::assertSame("text: |+\n  first line\n  second line\n  \n", $yaml);
        self::assertSame(
            "first line\nsecond line\n\n",
            (new YamlParser(preferPlainArrays: true))->parse($yaml)['text'],
        );
    }

    public function testRejectsDuplicateYamlPropertyNames(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationCollision::class)
            ->build();

        $this->expectException(YamlDumperException::class);
        (new YamlDumper($config))->dump(new YamlEntitySerializationCollision());
    }

    public function testRejectsStyleAttributesIncompatibleWithPropertyValues(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationInvalidStyle::class)
            ->build();

        $this->expectException(YamlDumperException::class);
        (new YamlDumper($config))->dump(new YamlEntitySerializationInvalidStyle());
    }

    public function testRejectsInvalidTagAttributeWhenSerializingRegisteredEntity(): void
    {
        $config = DumpingConfigBuilder::create()
            ->withEntityClass(YamlEntitySerializationInvalidTag::class)
            ->build();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid YAML tag: not a valid tag');
        (new YamlDumper($config))->dump(new YamlEntitySerializationInvalidTag());
    }
}
