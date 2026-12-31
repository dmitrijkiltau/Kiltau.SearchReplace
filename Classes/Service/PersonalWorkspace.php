<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Command\RebaseWorkspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;

/**
 * The workspace of the current user, the only one this package reads and writes
 */
#[Flow\Scope('singleton')]
class PersonalWorkspace
{
    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    /**
     * A workspace without changes that lags behind its base is updated first, which the backend also does on its own.
     * One with changes stays outdated.
     */
    public function prepare(ContentRepository $contentRepository): Workspace
    {
        $user = $this->userService->getCurrentUser() ?? throw new \RuntimeException('No user is logged in', 1767200000);
        $this->workspaceService->createPersonalWorkspaceForUserIfMissing($contentRepository->id, $user);
        $workspace = $this->workspaceService->getPersonalWorkspaceForUser($contentRepository->id, $user->getId());
        if ($workspace->status === WorkspaceStatus::OUTDATED && !$workspace->hasPublishableChanges()) {
            $contentRepository->handle(RebaseWorkspace::create($workspace->workspaceName));
            $workspace = $this->workspaceService->getPersonalWorkspaceForUser($contentRepository->id, $user->getId());
        }
        return $workspace;
    }
}
