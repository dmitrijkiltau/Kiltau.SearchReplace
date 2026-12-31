<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * The matches in one property of one node
 */
#[Flow\Proxy(false)]
final readonly class ValueMatches
{
    /**
     * @param list<Occurrence> $occurrences
     */
    public function __construct(
        public Node $node,
        public TextProperty $property,
        public string $value,
        public array $occurrences,
        public bool $isEditable,
    ) {
    }
}
