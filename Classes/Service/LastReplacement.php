<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Service;

use Kiltau\SearchReplace\Domain\Replacement;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Session\SessionInterface;

/**
 * The last replacement of each content repository, kept in the session: until the user logs out or it expires
 */
#[Flow\Scope('singleton')]
class LastReplacement
{
    #[Flow\Inject]
    protected SessionInterface $session;

    public function remember(ContentRepositoryId $contentRepositoryId, Replacement $replacement): void
    {
        $this->session->putData($this->key($contentRepositoryId), $replacement);
    }

    public function has(ContentRepositoryId $contentRepositoryId): bool
    {
        return $this->session->getData($this->key($contentRepositoryId)) instanceof Replacement;
    }

    /**
     * @param WorkspaceName $workspaceName of the current user, who can differ from the one who replaced, e.g. when
     *                                     impersonating someone
     */
    public function find(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): ?Replacement
    {
        $replacement = $this->session->getData($this->key($contentRepositoryId));
        return $replacement instanceof Replacement && $replacement->workspaceName === $workspaceName->value
            ? $replacement
            : null;
    }

    public function forget(ContentRepositoryId $contentRepositoryId): void
    {
        $this->session->putData($this->key($contentRepositoryId), null);
    }

    private function key(ContentRepositoryId $contentRepositoryId): string
    {
        return 'Kiltau.SearchReplace:lastReplacement:' . $contentRepositoryId->value;
    }
}
