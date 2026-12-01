# PHP YAML Parser

Parse and dump YAML in PHP. Supports YAML 1.2, YAML 1.1, tags, anchors,
aliases, merge keys, multiple documents, and source metadata.

## Installation

Requires PHP 8.2 or later.

```bash
composer require maxbeckers/php-yaml-parser
```

## Parse YAML

```php
use MaxBeckers\YamlParser\YamlParser;

$parser = new YamlParser();
$data = $parser->parse("service: api\nenabled: true");
echo $data['service']; // api

$data = $parser->parseFile('config.yaml', stripWrapperOnSingleItem: true);
```

Collections are `ArrayObject` instances by default, preserving shared and
cyclic collection identity. For ordinary PHP arrays, use
`parsePlainArray($yaml)` or `parseFilePlainArray($path)`. Cyclic collections
still use `ArrayObject`; shared identity may be lost in plain-array mode.

**Document wrappers:** `parse()` unwraps a single document by default;
`parseFile()` keeps the document list by default. Set
`stripWrapperOnSingleItem` explicitly when you need consistent behavior.
Multiple documents always remain a list.

### Configure parsing

```php
use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\YamlParser;

$parser = new YamlParser(config: new ParsingConfig(
    returnPlainArrays: true,
    maxDepth: 64,
    maxFileSize: 10 * 1024 * 1024, // bytes; file methods only
    preserveMetadata: true,
));
```

`strictMode` defaults to `true`. Depth and file-size limits default to
unlimited; metadata and plain-array output are opt-in.

## Dump YAML

```php
use MaxBeckers\YamlParser\YamlDumper;

$dumper = new YamlDumper();
$yaml = $dumper->dump(['service' => 'api', 'enabled' => true]);
// service: api
// enabled: true

$stream = $dumper->dumpDocuments([
    ['service' => 'api'],
    ['service' => 'worker'],
]);
```

`dump()` emits one document; `dumpDocuments()` emits a stream. An empty stream
produces an empty string.

Supported values include scalars, arrays, `ArrayObject`, `stdClass`, and
[registered entities](#dump-php-entities). Non-UTF-8 strings are emitted as
`!!binary`. Unsupported values, invalid styles, and depth violations throw
`YamlDumperException`.

### Configure dumping

```php
use MaxBeckers\YamlParser\Config\DumpingConfig;
use MaxBeckers\YamlParser\Format\Version;
use MaxBeckers\YamlParser\YamlDumper;

$dumper = new YamlDumper(new DumpingConfig(
    version: Version::VERSION_1_2, // or VERSION_1_1
    indent: 2,
    flowCollections: false,
    emitDocumentMarkers: false,
    emitDocumentEndMarker: false,
    maxDepth: 128,
));
```

### Value and identity limitations

- List-shaped arrays, including `[]`, dump as sequences; associative arrays and
  `stdClass` dump as mappings. Use [metadata](#preserve-collection-kinds) or
  [nodes](#work-with-yaml-nodes) when an empty mapping must stay a mapping.
- PHP key coercion can collapse YAML keys such as integer `1` and string `"1"`.
  Duplicate scalar keys in value mode are last-value-wins.
- Shared or cyclic `ArrayObject`, `stdClass`, and registered entities use
  anchors and aliases. Shared or recursive PHP array references are rejected;
  use `ArrayObject` or nodes instead.
- Value parsing resolves merges and may transform tags: `!!binary` becomes bytes
  and `!!timestamp` may become `DateTimeImmutable`. Value dumping cannot restore
  discarded syntax or dump `DateTimeInterface` objects.

## Work with YAML nodes

Use graph mode to retain collection kinds, typed or complex keys, duplicate
pairs, tags, anchors, aliases, merge entries, and document boundaries.

```php
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;

$graph = (new YamlParser())->parseGraph("defaults: &base {retries: 3}\nworker: *base");
$yaml = (new YamlDumper())->dumpStream($graph);
```

`parseFileGraph($path)` also returns a `StreamNode`. Graph parsing does not
invoke custom tag handlers. It retains recognized `%YAML` and `%TAG`
directives, but not comments or presentation styles; it is not a lossless
source AST. Explicit block-key syntax remains subject to parser normalization.

Construct nodes directly when needed:

```php
use MaxBeckers\YamlParser\Node\AliasNode;
use MaxBeckers\YamlParser\Node\MappingNode;
use MaxBeckers\YamlParser\Node\ScalarNode;
use MaxBeckers\YamlParser\YamlDumper;

$defaults = new MappingNode(
    [[new ScalarNode('retries'), new ScalarNode(3)]],
    nodeAnchor: 'base',
);
$root = new MappingNode([
    [new ScalarNode('defaults'), $defaults],
    [new ScalarNode('worker'), new AliasNode('base')],
]);
$yaml = (new YamlDumper())->dumpNode($root);
```

`MappingNode` takes ordered `[key, value]` node pairs; `SequenceNode` takes a
list of nodes. Scalar styles are `auto`, `plain`, `single`, `double`,
`literal`, and `folded`; collections support `auto`, `block`, and `flow`.
Literal and folded scalars also support `auto`, `strip`, `clip`, and `keep`
chomping. Block scalar styles reject carriage returns and flow contexts.
Use `Format\Style` and `Format\Chomping` constants for these values; strings
remain supported.

Aliases must follow their anchor in the same document. Forward aliases accepted
by the parser are rejected by the dumper. Custom tag handles require a matching
`%TAG` directive in the same document; duplicate version or tag-handle
directives are rejected.

### Preserve collection kinds

For value-mode round trips, metadata can distinguish empty mappings from empty
sequences:

```php
use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\YamlDumper;
use MaxBeckers\YamlParser\YamlParser;

$parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
$value = $parser->parse('emptyMapping: {}');
$yaml = (new YamlDumper())->dumpWithMetadata($value, $parser->getMetadataProvider());
```

Pass the same unmodified result and its provider; changed values or ambiguous
collection kinds are rejected. Metadata preserves shape, not tags, source
spelling, merge syntax, or identity already lost in value parsing. Use graph
mode when those distinctions matter.

## Dump PHP entities

Register classes or interfaces explicitly. Only initialized public instance
properties are serialized.

```php
use MaxBeckers\YamlParser\Attribute\YamlIgnore;
use MaxBeckers\YamlParser\Attribute\YamlName;
use MaxBeckers\YamlParser\Attribute\YamlStyle;
use MaxBeckers\YamlParser\Config\DumpingConfigBuilder;
use MaxBeckers\YamlParser\Format\Chomping;
use MaxBeckers\YamlParser\Format\Style;
use MaxBeckers\YamlParser\YamlDumper;

final class Account
{
    #[YamlName('user-id')]
    public int $id = 42;

    #[YamlStyle(Style::LITERAL, Chomping::KEEP)]
    public string $notes = "active\n\n";

    #[YamlIgnore]
    public string $accessToken = 'sensitive';
}

$config = DumpingConfigBuilder::create()
    ->withEntityClass(Account::class)
    ->build();
$yaml = (new YamlDumper($config))->dump(new Account());
// user-id: 42
// notes: |+
//   active
```

`YamlName` renames a property; `YamlIgnore` excludes it. `YamlTag` and
`YamlStyle` configure tags and styles on classes or properties. These
attributes affect dumping only, not parsing or hydration.

Private, protected, static, and uninitialized properties are skipped.
Getters are not called. On PHP 8.4+, hooked public properties must be ignored
or dumping fails without invoking the hook. Duplicate output names are
rejected. **Public properties may contain secrets:** explicitly ignore them or
do not register the class. Internal objects, including `DateTimeInterface`,
are unsupported.

## Custom tag handlers

```php
use MaxBeckers\YamlParser\Tag\CustomTagHandler;
use MaxBeckers\YamlParser\YamlParser;

$parser = new YamlParser();
$parser->getTagRegistry()->register(new CustomTagHandler(
    '!upper',
    static fn (mixed $value): string => strtoupper((string) $value),
));

$data = $parser->parse('name: !upper jane');
echo $data['name']; // JANE
```

Handlers can accept a second `NodeMetadataInterface` argument for source
location and tag information. Register the expanded URI for `%TAG` shorthand.

## Source metadata

```php
use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\Service\ErrorReporter;
use MaxBeckers\YamlParser\YamlParser;

$parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
$data = $parser->parse("name: Jane\nitems:\n  - one\n");
$metadata = $parser->getMetadataProvider();

$node = $metadata->getMetadata('items.0');
$key = $metadata->getKeyMetadata('name');
$kind = $metadata->getNodeKind('items'); // sequence
echo (new ErrorReporter())->formatForPath('Invalid item', $metadata, 'items.0');
// Invalid item at line 3, column 4
```

Use segment arrays such as `['key.with.dots', 0]` for literal dots or integer
keys. `getNodeKind()` returns `mapping`, `sequence`, `scalar`, or `null`.
`getResolvedNodeKind()` can follow unambiguous aliases and merges; unavailable
or ambiguous kinds return `null`. Descendants reached through an alias or
merge have no source location at that occurrence.

## Tests and compatibility

The PHPUnit suite covers YAML test-suite fixtures and value round trips in both
output modes. These checks use this library's parser and dumper; they do not
independently prove full YAML specification compliance.

Merge keys are supported as an extension, not YAML 1.2 core. Graph mode retains
merge entries; value mode resolves them.

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

---

**Questions or Issues?** Please open an issue on [GitHub](https://github.com/maxbeckers/php-yaml-parser/issues).

---

**Built with ❤️ for PHP developers**
