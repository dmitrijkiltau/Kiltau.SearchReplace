<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\Change;
use Kiltau\SearchReplace\Domain\Outcome;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\Selection;
use Kiltau\SearchReplace\Domain\Skipped;
use Kiltau\SearchReplace\Domain\TextMatcher;
use Kiltau\SearchReplace\Domain\TextProperty;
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
 * Replaces the chosen matches and undoes that, one command per node. A node that fails does not stop the others.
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
        $edits = [];
        foreach (Selection::group($ids) as $dimension => $nodes) {
            foreach ($nodes as $nodeId => $properties) {
                foreach ($properties as $name => ['hash' => $hash, 'indexes' => $indexes]) {
                    $edits[$dimension][$nodeId][$name] = [
                        'hash' => $hash,
                        'count' => count($indexes),
                        'value' => static function (string $value, TextProperty $property) use ($term, $indexes): string|Skipped {
                            $new = TextMatcher::replace($value, $property->isHtml, $term, $indexes, $property->isLink);
                            return match (true) {
                                $new === $value => $new,
                                $property->exceedsMaximumLength($value, $new) => Skipped::TooLong,
                                TextMatcher::addsUnsafeLink($value, $new, $property->isHtml, $property->isLink) => Skipped::UnsafeLink,
                                default => $new,
                            };
                        },
                    ];
                }
            }
        }
        return $this->write($contentRepository, $workspaceName, $edits, true);
    }

    /**
     * Puts back the values as they were. One that changed since the replacement is left alone.
     *
     * @param list<Change> $changes
     * @return list<Outcome>
     */
    public function undo(ContentRepository $contentRepository, WorkspaceName $workspaceName, array $changes): array
    {
        $edits = [];
        foreach ($changes as $change) {
            $edits[$change->dimension][$change->node][$change->propertyName] = [
                'hash' => $change->hash,
                'count' => $change->count,
                'value' => static fn (): string => $change->previousValue,
            ];
        }
        return $this->write($contentRepository, $workspaceName, $edits, false);
    }

    /**
     * @param array<string,array<string,array<string,array{hash: string, count: int, value: \Closure}>>> $edits by dimension, node and property
     * @param bool $isUndoable whether the outcomes tell how to undo them
     * @return list<Outcome>
     */
    private function write(ContentRepository $contentRepository, WorkspaceName $workspaceName, array $edits, bool $isUndoable): array
    {
        $dimensions = $this->contentAccess->dimensions($contentRepository);
        $outcomes = [];
        foreach ($edits as $hash => $nodes) {
            if (!isset($dimensions[$hash])) {
                continue;
            }
            foreach ($nodes as $nodeId => $properties) {
                array_push($outcomes, ...$this->writeNode(
                    $contentRepository,
                    $workspaceName,
                    $dimensions[$hash],
                    NodeAggregateId::fromString((string)$nodeId),
                    $properties,
                    $isUndoable,
                ));
            }
        }
        return $outcomes;
    }

    /**
     * @param array<string,array{hash: string, count: int, value: \Closure}> $properties the hash is the one of the value
     *                                                                               that is expected there
     * @return list<Outcome>
     */
    private function writeNode(
        ContentRepository $contentRepository,
        WorkspaceName $workspaceName,
        DimensionSpacePoint $dimension,
        NodeAggregateId $nodeAggregateId,
        array $properties,
        bool $isUndoable,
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
        $outcome = static fn (string $name, int $count, ?Skipped $skipped = null, ?Change $change = null)
            => new Outcome($dimension, $document, $node, $name, $count, $skipped, $change);

        $outcomes = [];
        $values = [];
        $written = [];
        $textProperties = $node === null ? [] : $this->contentAccess->textProperties($contentRepository, $node);
        foreach ($properties as $name => ['hash' => $hash, 'count' => $count, 'value' => $newValue]) {
            $name = (string)$name;
            $property = $textProperties[$name] ?? null;
            $value = $property === null ? null : $node?->getProperty($name);
            if (!is_string($value)) {
                $outcomes[] = $outcome($name, $count, Skipped::Missing);
                continue;
            }
            if (!hash_equals(Selection::hash($value), $hash)) {
                $outcomes[] = $outcome($name, $count, Skipped::Changed);
                continue;
            }
            $new = $newValue($value, $property);
            if ($new instanceof Skipped) {
                $outcomes[] = $outcome($name, $count, $new);
                continue;
            }
            if ($new === $value) {
                continue;
            }
            $values[$name] = $new;
            $written[$name] = [$count, $isUndoable
                ? new Change($dimension->hash, $nodeAggregateId->value, $name, Selection::hash($new), $value, $count)
                : null];
        }

        if ($node === null || $values === []) {
            return $outcomes;
        }
        $skipped = null;
        try {
            if ($this->contentAccess->isDenied($node)) {
                foreach ($written as $name => [$count]) {
                    $outcomes[] = $outcome((string)$name, $count, Skipped::Denied);
                }
                return $outcomes;
            }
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
        foreach ($written as $name => [$count, $change]) {
            $outcomes[] = $outcome((string)$name, $count, $skipped, $skipped === null ? $change : null);
        }
        return $outcomes;
    }
}
