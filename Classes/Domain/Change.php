<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * One value as a replacement changed it, with what it takes to undo that
 */
#[Flow\Proxy(false)]
final readonly class Change
{
    /**
     * @param string $dimension hash of the dimension space point
     * @param string $hash of the value the replacement wrote, {@see Selection::hash()}
     * @param string $previousValue what was there before
     * @param int $count of replaced matches
     */
    public function __construct(
        public string $dimension,
        public string $node,
        public string $propertyName,
        public string $hash,
        public string $previousValue,
        public int $count,
    ) {
    }
}
