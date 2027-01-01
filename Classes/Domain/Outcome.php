<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * What became of the matches in one property, when replacing or undoing
 */
#[Flow\Proxy(false)]
final readonly class Outcome
{
    /**
     * @param Node|null $node NULL if it is gone, as is the document
     * @param int $count of matches
     * @param Skipped|null $skipped NULL if they were replaced or restored
     * @param Change|null $change how to undo them, if they were replaced
     */
    public function __construct(
        public DimensionSpacePoint $dimension,
        public ?Node $document,
        public ?Node $node,
        public string $propertyName,
        public int $count,
        public ?Skipped $skipped = null,
        public ?Change $change = null,
    ) {
    }
}
