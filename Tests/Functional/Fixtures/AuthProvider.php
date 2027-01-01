<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Feature\Security\Dto\UserId;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;

/**
 * Grants everything, except changing the nodes a test names
 */
#[Flow\Proxy(false)]
final class AuthProvider implements AuthProviderInterface
{
    /** @var list<string> node ids whose change is denied */
    public static array $denied = [];

    /** @var list<string> node ids whose change fails with an error */
    public static array $failing = [];

    public function getAuthenticatedUserId(): UserId
    {
        return UserId::forSystemUser();
    }

    public function getVisibilityConstraints(WorkspaceName $workspaceName): VisibilityConstraints
    {
        return VisibilityConstraints::createEmpty();
    }

    public function canReadNodesFromWorkspace(WorkspaceName $workspaceName): Privilege
    {
        return Privilege::granted('Reading is not restricted');
    }

    public function canExecuteCommand(CommandInterface $command): Privilege
    {
        if ($command instanceof SetNodeProperties) {
            if (in_array($command->nodeAggregateId->value, self::$failing, true)) {
                throw new \RuntimeException('Failure set up by the test', 1798761600);
            }
            if (in_array($command->nodeAggregateId->value, self::$denied, true)) {
                return Privilege::denied('Denial set up by the test');
            }
        }
        return Privilege::granted('Not restricted by the test');
    }
}
