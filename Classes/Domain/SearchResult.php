<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final readonly class SearchResult
{
    /**
     * @param list<PageMatches> $pages
     * @param int $count of the matches listed
     * @param bool $isTruncated there are more matches than are listed
     */
    public function __construct(
        public array $pages,
        public int $count,
        public bool $isTruncated,
    ) {
    }
}
