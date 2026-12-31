<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * The matches on one page in one language
 */
#[Flow\Proxy(false)]
final readonly class PageMatches
{
    /**
     * @param list<ValueMatches> $values in the order of the page
     */
    public function __construct(
        public Node $document,
        public DimensionSpacePoint $dimension,
        public array $values,
    ) {
    }
}
