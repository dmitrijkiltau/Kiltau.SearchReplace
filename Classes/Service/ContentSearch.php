<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\PageMatches;
use Kiltau\SearchReplace\Domain\SearchResult;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\TextMatcher;
use Kiltau\SearchReplace\Domain\ValueMatches;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;

/**
 * Walks the node tree of each site and language and matches the text properties
 */
#[Flow\Scope('singleton')]
class ContentSearch
{
    public const int LIMIT = 500;

    #[Flow\Inject]
    protected ContentAccess $contentAccess;

    /**
     * @param string|null $dimension hash of the only language to search, NULL for all
     * @param string|null $site node name of the only site to search, NULL for all
     */
    public function search(
        ContentRepository $contentRepository,
        WorkspaceName $workspaceName,
        SearchTerm $term,
        ?string $dimension = null,
        ?string $site = null,
    ): SearchResult {
        $pages = [];
        $count = 0;
        $isTruncated = false;
        // values that are the same in every language are listed once
        $shared = [];
        foreach ($this->contentAccess->dimensions($contentRepository) as $hash => $dimensionSpacePoint) {
            if ($term->isEmpty() || ($dimension !== null && $dimension !== $hash)) {
                continue;
            }
            $subgraph = $this->contentAccess->subgraph($contentRepository, $workspaceName, $dimensionSpacePoint);
            $sitesRoot = $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites());
            if ($sitesRoot === null) {
                continue;
            }
            foreach ($subgraph->findChildNodes($sitesRoot->aggregateId, FindChildNodesFilter::create()) as $siteNode) {
                if ($site !== null && $siteNode->name?->value !== $site) {
                    continue;
                }
                $subtree = $subgraph->findSubtree($siteNode->aggregateId, FindSubtreeFilter::create());
                if ($subtree !== null) {
                    $this->searchPage($contentRepository, $subtree, $dimensionSpacePoint, $term, $pages, $count, $isTruncated, $shared);
                }
                if ($isTruncated) {
                    break 2;
                }
            }
        }
        return new SearchResult($pages, $count, $isTruncated);
    }

    /**
     * A page and then the pages below it
     *
     * @param list<PageMatches> $pages
     * @param array<string,bool> $shared
     */
    private function searchPage(
        ContentRepository $contentRepository,
        Subtree $page,
        DimensionSpacePoint $dimension,
        SearchTerm $term,
        array &$pages,
        int &$count,
        bool &$isTruncated,
        array &$shared,
    ): void {
        $values = [];
        $subpages = [];
        $queue = [$page];
        while ($queue !== [] && !$isTruncated) {
            $current = array_shift($queue);
            $children = [];
            foreach ($current->children as $child) {
                if ($contentRepository->getNodeTypeManager()->getNodeType($child->node->nodeTypeName)
                    ?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT)
                ) {
                    $subpages[] = $child;
                } else {
                    $children[] = $child;
                }
            }
            // depth first keeps the elements in the order of the page
            array_unshift($queue, ...$children);

            $node = $current->node;
            // a node of another language that shines through is listed with its own language
            if ($node->originDimensionSpacePoint->hash !== $dimension->hash) {
                continue;
            }
            foreach ($this->contentAccess->textProperties($contentRepository, $node) as $property) {
                $value = $node->getProperty($property->name);
                $key = $node->aggregateId->value . ':' . $property->name;
                if (!is_string($value) || isset($shared[$key])) {
                    continue;
                }
                $occurrences = TextMatcher::find($value, $property->isHtml, $term);
                if ($occurrences === []) {
                    continue;
                }
                if ($property->isShared) {
                    $shared[$key] = true;
                }
                if (count($occurrences) > self::LIMIT - $count) {
                    $isTruncated = true;
                    $occurrences = array_slice($occurrences, 0, self::LIMIT - $count);
                    if ($occurrences === []) {
                        break;
                    }
                }
                $count += count($occurrences);
                $values[] = new ValueMatches($node, $property, $value, $occurrences, $this->contentAccess->isEditable($node));
            }
        }
        if ($values !== []) {
            $pages[] = new PageMatches($page->node, $dimension, $values);
        }
        foreach ($subpages as $subpage) {
            if (!$isTruncated) {
                $this->searchPage($contentRepository, $subpage, $dimension, $term, $pages, $count, $isTruncated, $shared);
            }
        }
    }
}
