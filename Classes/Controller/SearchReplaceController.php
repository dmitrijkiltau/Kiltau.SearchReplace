<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Controller;

use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Service\ContentAccess;
use Kiltau\SearchReplace\Service\ContentSearch;
use Kiltau\SearchReplace\Service\Labels;
use Kiltau\SearchReplace\Service\PersonalWorkspace;
use Kiltau\SearchReplace\Service\Presenter;
use Kiltau\SearchReplace\Service\Replacer;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;

/**
 * Finds text across all pages and replaces it in the personal workspace of the current user, never in live
 */
#[Flow\Scope('singleton')]
class SearchReplaceController extends AbstractModuleController
{
    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected PersonalWorkspace $personalWorkspace;

    #[Flow\Inject]
    protected ContentAccess $contentAccess;

    #[Flow\Inject]
    protected ContentSearch $contentSearch;

    #[Flow\Inject]
    protected Replacer $replacer;

    #[Flow\Inject]
    protected Presenter $presenter;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    /**
     * The form, and the matches. With replace, they show the result of replacing and can be chosen.
     */
    public function indexAction(
        string $query = '',
        string $replacement = '',
        bool $matchCase = false,
        bool $wholeWords = false,
        string $dimension = '',
        string $site = '',
        bool $replace = false,
    ): void {
        $contentRepository = $this->contentRepository();
        $term = new SearchTerm($query, $replacement, $matchCase, $wholeWords);
        $languages = array_map(
            fn (DimensionSpacePoint $point) => $this->labels->language($contentRepository, $point),
            $this->contentAccess->dimensions($contentRepository)
        );
        $sites = [];
        foreach ($this->siteRepository->findAll() as $entry) {
            $sites[$entry->getNodeName()->value] = $entry->getName();
        }
        $dimension = isset($languages[$dimension]) ? $dimension : '';
        $site = isset($sites[$site]) ? $site : '';

        $pages = [];
        $result = null;
        $isOutdated = false;
        if (!$term->isEmpty()) {
            $workspace = $this->personalWorkspace->prepare($contentRepository);
            $isOutdated = $workspace->status === WorkspaceStatus::OUTDATED;
            $result = $this->contentSearch->search(
                $contentRepository,
                $workspace->workspaceName,
                $term,
                $dimension === '' ? null : $dimension,
                $site === '' ? null : $site,
            );
            $pages = $this->presenter->pages($contentRepository, $workspace->workspaceName, $term, $result, $replace);
        }

        $this->view->assignMultiple([
            'query' => $query,
            'replacement' => $replacement,
            'replace' => $replace,
            'matchCase' => $matchCase,
            'wholeWords' => $wholeWords,
            'dimension' => $dimension,
            'site' => $site,
            'languages' => $languages,
            'sites' => $sites,
            'isSearched' => $result !== null,
            'isOutdated' => $isOutdated,
            'pages' => $pages,
            'count' => $result?->count ?? 0,
            'isTruncated' => $result?->isTruncated ?? false,
        ]);
    }

    public function initializeApplyAction(): void
    {
        // the list of ids, whatever its length
        $this->arguments->getArgument('matches')->getPropertyMappingConfiguration()->allowAllProperties();
    }

    /**
     * Replaces the chosen matches of a search. Loaded by htmx in place of the preview.
     *
     * @param array<string> $matches the ids of the chosen matches
     */
    public function applyAction(
        string $query,
        string $replacement = '',
        bool $matchCase = false,
        bool $wholeWords = false,
        array $matches = [],
    ): void {
        // Flow protects only unsafe methods against CSRF
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
        $contentRepository = $this->contentRepository();
        $term = new SearchTerm($query, $replacement, $matchCase, $wholeWords);
        $workspaceName = $this->personalWorkspace->prepare($contentRepository)->workspaceName;
        $outcomes = $this->replacer->replace($contentRepository, $workspaceName, $term, $matches);

        $this->view->assignMultiple([
            'report' => $this->presenter->report($contentRepository, $outcomes),
            'workspaceName' => $workspaceName->value,
        ]);
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }
}
