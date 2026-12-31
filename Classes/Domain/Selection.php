<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * The matches a user chose, as the check boxes of the preview send them
 */
#[Flow\Proxy(false)]
final class Selection
{
    public static function id(string $dimension, string $node, string $property, string $value, int $index): string
    {
        return implode(':', [$dimension, $node, $property, self::hash($value), $index]);
    }

    /**
     * Tells whether a value is still the one the preview showed
     */
    public static function hash(string $value): string
    {
        return hash('xxh128', $value);
    }

    /**
     * @param array<mixed> $ids anything that is not an id is ignored
     * @return array<string,array<string,array<string,array{hash: string, indexes: list<int>}>>> by dimension, node and property
     */
    public static function group(array $ids): array
    {
        $selection = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^([a-f0-9]+):([a-z0-9\-]{1,64}):([^:]+):([a-f0-9]+):(\d+)$/', $id, $parts)) {
                continue;
            }
            [, $dimension, $node, $property, $hash, $index] = $parts;
            $selection[$dimension][$node][$property] ??= ['hash' => $hash, 'indexes' => []];
            $selection[$dimension][$node][$property]['indexes'][] = (int)$index;
        }
        return $selection;
    }
}
