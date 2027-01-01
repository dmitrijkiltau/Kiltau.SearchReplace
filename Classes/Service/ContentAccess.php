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
use Neos\Flow\Security\Policy\Role;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Content as far as the current user may see and edit it. On the command line, where nobody is logged in, that is the
 * user the command names.
 */
#[Flow\Scope('singleton')]
class ContentAccess
{
    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected UserService $userService;

    /** @var array<Role>|null of the user that is acted as, NULL for the one of the request */
    private ?array $actingRoles = null;

    /**
     * Runs with what the given user may see and edit. The content repository knows of nobody on the command line, so
     * its own checks are off and {@see self::isDenied()} has to be asked before writing.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function actingAs(User $user, \Closure $do): mixed
    {
        $this->actingRoles = $this->userService->getAllRoles($user);
        try {
            return $this->securityContext->withoutAuthorizationChecks($do);
        } finally {
            $this->actingRoles = null;
        }
    }

    /**
     * Whether writing has to be refused here, as the content repository does not do it
     */
    public function isDenied(Node $node): bool
    {
        return $this->actingRoles !== null && !$this->isEditable($node);
    }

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
            $this->authorizationService->getVisibilityConstraints($contentRepository->id, $this->roles())
        );
    }

    public function isEditable(Node $node): bool
    {
        return $this->authorizationService->getNodePermissions($node, $this->roles())->edit;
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

    /**
     * @return array<Role>
     */
    private function roles(): array
    {
        return $this->actingRoles ?? $this->securityContext->getRoles();
    }
}
