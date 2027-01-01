<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\Flow\Annotations as Flow;

/**
 * Where to search. NULL does not limit it.
 */
#[Flow\Proxy(false)]
final readonly class Scope
{
    /**
     * @param string|null $dimension hash of the only language to search
     * @param string|null $site node name of the only site to search
     * @param NodeAggregateId|null $page the only page to search, with the pages below it
     * @param NodeTypeName|null $nodeType only elements of this type or of one that extends it are searched
     */
    public function __construct(
        public ?string $dimension = null,
        public ?string $site = null,
        public ?NodeAggregateId $page = null,
        public ?NodeTypeName $nodeType = null,
    ) {
    }
}
