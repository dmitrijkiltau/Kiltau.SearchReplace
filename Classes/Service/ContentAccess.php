<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\TextProperty;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Content as far as the current user may see and edit it
 */
#[Flow\Scope('singleton')]
class ContentAccess
{
    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected Context $securityContext;

    /**
     * @return array<string,DimensionSpacePoint> the languages by hash
     */
    public function dimensions(ContentRepository $contentRepository): array
    {
        $dimensions = [];
        foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $dimensionSpacePoint) {
            $dimensions[$dimensionSpacePoint->hash] = $dimensionSpacePoint;
        }
        return $dimensions;
    }

    /**
     * Includes hidden content, leaves out deleted content and what the user may not read
     */
    public function subgraph(ContentRepository $contentRepository, WorkspaceName $workspaceName, DimensionSpacePoint $dimension): ContentSubgraphInterface
    {
        return $contentRepository->getContentGraph($workspaceName)->getSubgraph(
            $dimension,
            $this->authorizationService->getVisibilityConstraints($contentRepository->id, $this->securityContext->getRoles())
        );
    }

    public function isEditable(Node $node): bool
    {
        return $this->authorizationService->getNodePermissions($node, $this->securityContext->getRoles())->edit;
    }

    /**
     * @return array<string,TextProperty> by name
     */
    public function textProperties(ContentRepository $contentRepository, Node $node): array
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        $properties = [];
        foreach ($nodeType === null ? [] : TextProperty::ofNodeType($nodeType->getFullConfiguration()) as $property) {
            $properties[$property->name] = $property;
        }
        return $properties;
    }
}
