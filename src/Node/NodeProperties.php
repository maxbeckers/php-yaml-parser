<?php

namespace MaxBeckers\YamlParser\Node;

use MaxBeckers\YamlParser\Exception\YamlDumperException;
use MaxBeckers\YamlParser\Format\Style;

/**
 * @internal
 */
final class NodeProperties
{
    public static function validate(?string $tag, ?string $anchor): void
    {
        if ($tag !== null && !self::isValidTag($tag)) {
            throw new \InvalidArgumentException("Invalid YAML tag: {$tag}");
        }
        if ($anchor !== null) {
            self::validateAnchor($anchor);
        }
    }

    public static function validateAnchor(string $anchor): void
    {
        if (preg_match('/^[^\x00-\x20\x7F\x{80}-\x{84}\x{85}\x{86}-\x{9F}\x{2028}\x{2029},\[\]{}\x{FFFE}\x{FFFF}]+$/uD', $anchor) !== 1) {
            throw new \InvalidArgumentException("Invalid YAML anchor name: {$anchor}");
        }
    }

    public static function validateCollectionStyle(string $style): void
    {
        if (!in_array($style, Style::COLLECTION, true)) {
            throw new \InvalidArgumentException('Collection style must be auto, block, or flow.');
        }
    }

    public static function isValidTag(string $tag): bool
    {
        if (preg_match('/^!![A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $tag) === 1
            || preg_match('/^!(?:[A-Za-z0-9]+)?![A-Za-z0-9_.:-]+$/D', $tag) === 1
            || preg_match('/^![A-Za-z0-9_.:-]*$/D', $tag) === 1
        ) {
            return true;
        }

        return str_starts_with($tag, '!<')
            && str_ends_with($tag, '>')
            && preg_match('/^!<[A-Za-z0-9\-._~:@!()*+,;=%\/&\[\]]+>$/D', $tag) === 1;
    }

    public static function renderTag(string $tag): string
    {
        if (!self::isValidTag($tag)) {
            throw new YamlDumperException("Invalid YAML tag: {$tag}");
        }
        if (str_starts_with($tag, '!<')) {
            return $tag;
        }

        return $tag;
    }
}
