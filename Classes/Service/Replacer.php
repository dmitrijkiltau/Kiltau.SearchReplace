<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\Outcome;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\Selection;
use Kiltau\SearchReplace\Domain\Skipped;
use Kiltau\SearchReplace\Domain\TextMatcher;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Log\ThrowableStorageInterface;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;

/**
 * Replaces the chosen matches, one command per node. A node that fails does not stop the others.
 */
#[Flow\Scope('singleton')]
class Replacer
{
    #[Flow\Inject]
    protected ContentAccess $contentAccess;

    #[Flow\Inject]
    protected ThrowableStorageInterface $throwableStorage;

    /**
     * @param array<mixed> $ids {@see Selection::id()}
     * @return list<Outcome>
     */
    public function replace(ContentRepository $contentRepository, WorkspaceName $workspaceName, SearchTerm $term, array $ids): array
    {
        $dimensions = $this->contentAccess->dimensions($contentRepository);
        $outcomes = [];
        foreach (Selection::group($ids) as $hash => $nodes) {
            if (!isset($dimensions[$hash])) {
                continue;
            }
            foreach ($nodes as $nodeId => $properties) {
                array_push($outcomes, ...$this->replaceInNode(
                    $contentRepository,
                    $workspaceName,
                    $dimensions[$hash],
                    NodeAggregateId::fromString((string)$nodeId),
                    $term,
                    $properties,
                ));
            }
        }
        return $outcomes;
    }

    /**
     * @param array<string,array{hash: string, indexes: list<int>}> $properties
     * @return list<Outcome>
     */
    private function replaceInNode(
        ContentRepository $contentRepository,
        WorkspaceName $workspaceName,
        DimensionSpacePoint $dimension,
        NodeAggregateId $nodeAggregateId,
        SearchTerm $term,
        array $properties,
    ): array {
        $subgraph = $this->contentAccess->subgraph($contentRepository, $workspaceName, $dimension);
        $node = $subgraph->findNodeById($nodeAggregateId);
        if ($node !== null && $node->originDimensionSpacePoint->hash !== $dimension->hash) {
            $node = null;
        }
        $document = $node === null ? null : $subgraph->findClosestNode(
            $nodeAggregateId,
            FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT)
        );
        $outcome = static fn (string $name, int $count, ?Skipped $skipped = null)
            => new Outcome($dimension, $document, $node, $name, $count, $skipped);

        $outcomes = [];
        $values = [];
        $counts = [];
        $textProperties = $node === null ? [] : $this->contentAccess->textProperties($contentRepository, $node);
        foreach ($properties as $name => ['hash' => $hash, 'indexes' => $indexes]) {
            $name = (string)$name;
            $property = $textProperties[$name] ?? null;
            $value = $property === null ? null : $node?->getProperty($name);
            if (!is_string($value)) {
                $outcomes[] = $outcome($name, count($indexes), Skipped::Missing);
                continue;
            }
            if (!hash_equals(Selection::hash($value), $hash)) {
                $outcomes[] = $outcome($name, count($indexes), Skipped::Changed);
                continue;
            }
            $new = TextMatcher::replace($value, $property->isHtml, $term, $indexes);
            if ($new === $value) {
                continue;
            }
            if ($property->exceedsMaximumLength($value, $new)) {
                $outcomes[] = $outcome($name, count($indexes), Skipped::TooLong);
                continue;
            }
            $values[$name] = $new;
            $counts[$name] = count($indexes);
        }

        if ($node === null || $values === []) {
            return $outcomes;
        }
        $skipped = null;
        try {
            $contentRepository->handle(SetNodeProperties::create(
                $workspaceName,
                $node->aggregateId,
                $node->originDimensionSpacePoint,
                PropertyValuesToWrite::fromArray($values)
            ));
        } catch (AccessDenied) {
            $skipped = Skipped::Denied;
        } catch (\Exception $exception) {
            $this->throwableStorage->logThrowable($exception);
            $skipped = Skipped::Failed;
        }
        foreach ($counts as $name => $count) {
            $outcomes[] = $outcome((string)$name, $count, $skipped);
        }
        return $outcomes;
    }
}
