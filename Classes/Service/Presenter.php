<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\Occurrence;
use Kiltau\SearchReplace\Domain\Outcome;
use Kiltau\SearchReplace\Domain\PageMatches;
use Kiltau\SearchReplace\Domain\Replacement;
use Kiltau\SearchReplace\Domain\SearchResult;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\Selection;
use Kiltau\SearchReplace\Domain\TextMatcher;
use Kiltau\SearchReplace\Domain\ValueMatches;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Turns matches and outcomes into what the Fusion components show
 */
#[Flow\Scope('singleton')]
class Presenter
{
    #[Flow\Inject]
    protected Labels $labels;

    /**
     * @param bool $isReplacing whether the rows can be chosen for replacing
     * @return list<array<string,mixed>>
     */
    public function pages(ContentRepository $contentRepository, WorkspaceName $workspaceName, SearchTerm $term, SearchResult $result, bool $isReplacing): array
    {
        $showLanguage = count($contentRepository->getVariationGraph()->getDimensionSpacePoints()) > 1;
        return array_map(fn (PageMatches $page) => [
            'label' => $this->labels->node($page->document),
            'icon' => $this->icon($contentRepository, $page->document),
            'language' => $showLanguage ? $this->labels->language($contentRepository, $page->dimension) : null,
            'isHidden' => $this->isHidden($page->document),
            'nodeAddress' => NodeAddress::create(
                $contentRepository->id,
                $workspaceName,
                $page->dimension,
                $page->document->aggregateId,
            )->toJson(),
            'rows' => array_merge(...array_map(
                fn (ValueMatches $value) => $this->rows($contentRepository, $term, $page, $value, $isReplacing),
                $page->values
            )),
        ], $result->pages);
    }

    /**
     * One row for each match
     *
     * @return list<array<string,mixed>>
     */
    private function rows(ContentRepository $contentRepository, SearchTerm $term, PageMatches $page, ValueMatches $matches, bool $isReplacing): array
    {
        $node = $matches->node;
        $property = $matches->property;
        $isDocument = $node->aggregateId->equals($page->document->aggregateId);
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        $label = $this->labels->property($nodeType, $property->name);
        $typeLabel = $isDocument ? '' : $this->labels->nodeType($nodeType);

        $allIndexes = array_map(static fn (Occurrence $occurrence) => $occurrence->index, $matches->occurrences);
        $exceedsTogether = $isReplacing && $property->maximumLength !== null && $property->exceedsMaximumLength(
            $matches->value,
            TextMatcher::replace($matches->value, $property->isHtml, $term, $allIndexes, $property->isLink)
        );

        return array_map(function (Occurrence $occurrence) use ($term, $page, $matches, $node, $property, $isDocument, $label, $typeLabel, $exceedsTogether, $contentRepository, $isReplacing) {
            $new = $isReplacing ? TextMatcher::replace($matches->value, $property->isHtml, $term, [$occurrence->index], $property->isLink) : null;
            $problem = match (true) {
                !$isReplacing => null,
                !$matches->isEditable => 'denied',
                $occurrence->crossesFormatting => 'formatting',
                $new === $matches->value => 'unchanged',
                $property->exceedsMaximumLength($matches->value, $new) => 'tooLong',
                TextMatcher::addsUnsafeLink($matches->value, $new, $property->isHtml, $property->isLink) => 'unsafeLink',
                default => null,
            };
            return [
                'id' => $isReplacing && $problem === null ? Selection::id(
                    $page->dimension->hash,
                    $node->aggregateId->value,
                    $property->name,
                    $matches->value,
                    $occurrence->index,
                ) : null,
                'problem' => $problem,
                'note' => $problem === null && $exceedsTogether ? 'tooLongTogether' : $problem,
                'maximumLength' => $property->maximumLength,
                'icon' => $this->icon($contentRepository, $node),
                'element' => $typeLabel === '' || $typeLabel === $label ? $label : $typeLabel . ' · ' . $label,
                'isHidden' => !$isDocument && $this->isHidden($node),
                'isShared' => $property->isShared,
                'isLink' => $occurrence->isLink,
                'linkText' => $occurrence->linkText,
                'before' => $occurrence->before,
                'text' => $occurrence->text,
                'after' => $occurrence->after,
                'replacement' => $occurrence->replacement,
            ];
        }, $matches->occurrences);
    }

    /**
     * @return array{id: string, query: string, replacement: string, count: int}
     */
    public function lastReplacement(Replacement $replacement): array
    {
        return [
            'id' => $replacement->id,
            'query' => $replacement->query,
            'replacement' => $replacement->replacement,
            'count' => $replacement->count(),
        ];
    }

    /**
     * What was replaced or restored and what was skipped, for each page
     *
     * @param list<Outcome> $outcomes
     * @return array{replaced: int, skipped: int, pages: list<array<string,mixed>>}
     */
    public function report(ContentRepository $contentRepository, array $outcomes): array
    {
        $showLanguage = count($contentRepository->getVariationGraph()->getDimensionSpacePoints()) > 1;
        $pages = [];
        $replaced = $skipped = 0;
        foreach ($outcomes as $outcome) {
            $key = $outcome->dimension->hash . $outcome->document?->aggregateId->value;
            $pages[$key] ??= [
                'label' => $outcome->document === null ? null : $this->labels->node($outcome->document),
                'icon' => $outcome->document === null ? 'question' : $this->icon($contentRepository, $outcome->document),
                'language' => $showLanguage ? $this->labels->language($contentRepository, $outcome->dimension) : null,
                'replaced' => 0,
                'skipped' => [],
            ];
            if ($outcome->skipped === null) {
                $pages[$key]['replaced'] += $outcome->count;
                $replaced += $outcome->count;
                continue;
            }
            $nodeType = $outcome->node === null
                ? null
                : $contentRepository->getNodeTypeManager()->getNodeType($outcome->node->nodeTypeName);
            $pages[$key]['skipped'][] = [
                'element' => $this->labels->property($nodeType, $outcome->propertyName),
                'reason' => $outcome->skipped->value,
                'count' => $outcome->count,
            ];
            $skipped += $outcome->count;
        }
        return ['replaced' => $replaced, 'skipped' => $skipped, 'pages' => array_values($pages)];
    }

    private function isHidden(Node $node): bool
    {
        return $node->tags->contain(NeosSubtreeTag::disabled());
    }

    private function icon(ContentRepository $contentRepository, Node $node): string
    {
        return $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->getConfiguration('ui.icon') ?? 'square';
    }
}
