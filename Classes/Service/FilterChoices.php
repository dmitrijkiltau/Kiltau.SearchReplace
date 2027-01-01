<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\TextProperty;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindDescendantNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\PropertyValue\Criteria\PropertyValueContains;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\PropertyName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;

/**
 * The pages and node types a search can be limited to. A site can have any number of pages, so only as many are read
 * as are listed.
 */
#[Flow\Scope('singleton')]
class FilterChoices
{
    public const int PAGE_LIMIT = 50;

    private const string INDENT = "\u{00A0}\u{00A0}\u{00A0}";

    #[Flow\Inject]
    protected ContentAccess $contentAccess;

    #[Flow\Inject]
    protected Labels $labels;

    /**
     * The first pages of all sites in the order of the tree, indented by their level. A page that not every language
     * has is listed too.
     *
     * @return array{pages: array<string,string>, hasMore: bool} labels by node aggregate id
     */
    public function pageTree(ContentRepository $contentRepository, WorkspaceName $workspaceName): array
    {
        $subgraphs = $this->subgraphs($contentRepository, $workspaceName);
        $pages = [];
        $hasMore = false;
        $walk = function (?NodeAggregateId $parent, int $level) use (&$walk, &$pages, &$hasMore, $subgraphs): void {
            foreach ($this->childPages($subgraphs, $parent) as $id => $page) {
                if (count($pages) === self::PAGE_LIMIT) {
                    $hasMore = true;
                }
                if ($hasMore) {
                    return;
                }
                $pages[$id] = str_repeat(self::INDENT, $level) . $this->labels->node($page);
                $walk($page->aggregateId, $level + 1);
            }
        };
        $walk(null, 0);
        return ['pages' => $pages, 'hasMore' => $hasMore];
    }

    /**
     * The pages whose title contains the text, each with the pages above it
     *
     * @return array{pages: array<string,string>, hasMore: bool} labels by node aggregate id
     */
    public function findPages(ContentRepository $contentRepository, WorkspaceName $workspaceName, string $title): array
    {
        $filter = FindDescendantNodesFilter::create(
            nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT,
            // the content repository takes the text for a pattern, in which these would stand for others
            propertyValue: PropertyValueContains::create(PropertyName::fromString('title'), addcslashes($title, '\\%_'), false),
            pagination: ['limit' => self::PAGE_LIMIT + 1],
        );
        $pages = [];
        foreach ($this->subgraphs($contentRepository, $workspaceName) as $subgraph) {
            $sitesRoot = $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites());
            foreach ($sitesRoot === null ? [] : $subgraph->findDescendantNodes($sitesRoot->aggregateId, $filter) as $page) {
                $id = $page->aggregateId->value;
                if (!isset($pages[$id])) {
                    $pages[$id] = $this->labelWithPath($subgraph, $page);
                }
            }
        }
        return [
            'pages' => array_slice($pages, 0, self::PAGE_LIMIT, true),
            'hasMore' => count($pages) > self::PAGE_LIMIT,
        ];
    }

    /**
     * @return array{id: string, label: string}|null NULL if there is no such page in any site
     */
    public function page(ContentRepository $contentRepository, WorkspaceName $workspaceName, string $id): ?array
    {
        $aggregateId = NodeAggregateId::tryFromString($id);
        foreach ($aggregateId === null ? [] : $this->subgraphs($contentRepository, $workspaceName) as $subgraph) {
            $page = $subgraph->findNodeById($aggregateId);
            if ($page === null || !$contentRepository->getNodeTypeManager()->getNodeType($page->nodeTypeName)
                    ?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT)
            ) {
                continue;
            }
            // the sites are below the root of all of them
            foreach ($subgraph->findAncestorNodes($aggregateId, FindAncestorNodesFilter::create()) as $ancestor) {
                if ($ancestor->nodeTypeName->equals(NodeTypeNameFactory::forSites())) {
                    return ['id' => $id, 'label' => $this->labelWithPath($subgraph, $page)];
                }
            }
        }
        return null;
    }

    /**
     * The types that have text to search, those of pages apart from those of content
     *
     * @return array{document: array<string,string>, content: array<string,string>} labels by node type name, in
     *                                                                            alphabetical order
     */
    public function nodeTypes(ContentRepository $contentRepository): array
    {
        $labels = $isDocument = [];
        foreach ($contentRepository->getNodeTypeManager()->getNodeTypes(false) as $nodeType) {
            if (TextProperty::ofNodeType($nodeType->getFullConfiguration()) !== []) {
                $labels[$nodeType->name->value] = $this->labels->nodeType($nodeType) ?: $nodeType->name->value;
                $isDocument[$nodeType->name->value] = $nodeType->isOfType(NodeTypeNameFactory::NAME_DOCUMENT);
            }
        }
        // two types of the same label are told apart by their name
        $occurrences = array_count_values($labels);
        foreach ($labels as $name => $label) {
            if ($occurrences[$label] > 1) {
                $labels[$name] = $label . ' (' . $name . ')';
            }
        }
        asort($labels, SORT_NATURAL | SORT_FLAG_CASE);
        $groups = ['document' => [], 'content' => []];
        foreach ($labels as $name => $label) {
            $groups[$isDocument[$name] ? 'document' : 'content'][$name] = $label;
        }
        return $groups;
    }

    /**
     * @return list<ContentSubgraphInterface> one for each language
     */
    private function subgraphs(ContentRepository $contentRepository, WorkspaceName $workspaceName): array
    {
        return array_values(array_map(
            fn ($dimension) => $this->contentAccess->subgraph($contentRepository, $workspaceName, $dimension),
            $this->contentAccess->dimensions($contentRepository)
        ));
    }

    /**
     * @param list<ContentSubgraphInterface> $subgraphs
     * @param NodeAggregateId|null $parent NULL for the sites
     * @return array<string,Node> by id, the first language wins
     */
    private function childPages(array $subgraphs, ?NodeAggregateId $parent): array
    {
        $filter = FindChildNodesFilter::create(
            nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT,
            pagination: ['limit' => self::PAGE_LIMIT + 1],
        );
        $pages = [];
        foreach ($subgraphs as $subgraph) {
            $parentId = $parent ?? $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites())?->aggregateId;
            foreach ($parentId === null ? [] : $subgraph->findChildNodes($parentId, $filter) as $page) {
                $pages[$page->aggregateId->value] ??= $page;
            }
        }
        return $pages;
    }

    /**
     * The title comes first, so that it stays visible when the label is cut off
     */
    private function labelWithPath(ContentSubgraphInterface $subgraph, Node $page): string
    {
        $path = [];
        $ancestors = $subgraph->findAncestorNodes(
            $page->aggregateId,
            FindAncestorNodesFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT)
        );
        // from the site down
        foreach ($ancestors->reverse() as $ancestor) {
            $path[] = $this->labels->node($ancestor);
        }
        $label = $this->labels->node($page);
        return $path === [] ? $label : $label . ' · ' . implode(' › ', $path);
    }
}
