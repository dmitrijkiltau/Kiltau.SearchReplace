<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Controller;

use Kiltau\SearchReplace\Domain\InvalidExpression;
use Kiltau\SearchReplace\Domain\Replacement;
use Kiltau\SearchReplace\Domain\Scope;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Service\ContentAccess;
use Kiltau\SearchReplace\Service\ContentSearch;
use Kiltau\SearchReplace\Service\FilterChoices;
use Kiltau\SearchReplace\Service\Labels;
use Kiltau\SearchReplace\Service\LastReplacement;
use Kiltau\SearchReplace\Service\PersonalWorkspace;
use Kiltau\SearchReplace\Service\Presenter;
use Kiltau\SearchReplace\Service\Replacer;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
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
    protected FilterChoices $filterChoices;

    #[Flow\Inject]
    protected Replacer $replacer;

    #[Flow\Inject]
    protected LastReplacement $lastReplacement;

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
        bool $regex = false,
        bool $linkTargets = false,
        string $page = '',
        string $nodeType = '',
    ): void {
        $contentRepository = $this->contentRepository();
        $term = new SearchTerm($query, $replacement, $matchCase, $wholeWords, $regex, $linkTargets);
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

        $workspace = $this->personalWorkspace->prepare($contentRepository);
        $chosenPage = $page === '' ? null : $this->filterChoices->page($contentRepository, $workspace->workspaceName, $page);
        $page = $chosenPage['id'] ?? '';
        $nodeTypes = $this->filterChoices->nodeTypes($contentRepository);
        $nodeType = isset($nodeTypes['document'][$nodeType]) || isset($nodeTypes['content'][$nodeType]) ? $nodeType : '';

        $pages = [];
        $result = null;
        $error = $term->error();
        if (!$term->isEmpty() && $error === null) {
            try {
                $result = $this->contentSearch->search($contentRepository, $workspace->workspaceName, $term, new Scope(
                    $dimension === '' ? null : $dimension,
                    $site === '' ? null : $site,
                    $page === '' ? null : NodeAggregateId::fromString($page),
                    $nodeType === '' ? null : NodeTypeName::fromString($nodeType),
                ));
                $pages = $this->presenter->pages($contentRepository, $workspace->workspaceName, $term, $result, $replace);
            } catch (InvalidExpression $exception) {
                $result = null;
                $error = $exception->getMessage();
            }
        }

        $last = null;
        if ($this->lastReplacement->has($contentRepository->id)) {
            $found = $this->lastReplacement->find($contentRepository->id, $workspace->workspaceName);
            $last = $found === null ? null : $this->presenter->lastReplacement($found);
        }

        $this->view->assignMultiple([
            'last' => $last,
            'query' => $query,
            'replacement' => $replacement,
            'replace' => $replace,
            'matchCase' => $matchCase,
            'wholeWords' => $wholeWords,
            'dimension' => $dimension,
            'site' => $site,
            'languages' => $languages,
            'sites' => $sites,
            'regex' => $regex,
            'linkTargets' => $linkTargets,
            'page' => $page,
            'nodeType' => $nodeType,
            'chosenPage' => $chosenPage,
            'nodeTypes' => $nodeTypes,
            'error' => $error,
            'isSearched' => $result !== null,
            'isOutdated' => $workspace->status === WorkspaceStatus::OUTDATED,
            'pages' => $pages,
            'count' => $result?->count ?? 0,
            'isTruncated' => $result?->isTruncated ?? false,
        ]);
    }

    /**
     * The pages to limit a search to. Loaded by htmx into the sidebar.
     *
     * @param string $find part of a title, empty for the first pages of the tree
     * @param string $page the chosen one, which stays listed
     */
    public function pagesAction(string $find = '', string $page = ''): void
    {
        $contentRepository = $this->contentRepository();
        $workspaceName = $this->personalWorkspace->prepare($contentRepository)->workspaceName;
        $find = trim($find);
        $choices = $find === ''
            ? $this->filterChoices->pageTree($contentRepository, $workspaceName)
            : $this->filterChoices->findPages($contentRepository, $workspaceName, $find);
        $chosenPage = $page === '' ? null : $this->filterChoices->page($contentRepository, $workspaceName, $page);

        $this->view->assignMultiple([
            'page' => $chosenPage['id'] ?? '',
            // listed on its own only if the choices do not hold it
            'chosenPage' => isset($choices['pages'][$page]) ? null : $chosenPage,
            'pages' => $choices['pages'],
            'hasMore' => $choices['hasMore'],
            'isNotFound' => $choices['pages'] === [],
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
        bool $regex = false,
        bool $linkTargets = false,
    ): void {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $term = new SearchTerm($query, $replacement, $matchCase, $wholeWords, $regex, $linkTargets);
        // a preview is only offered for an expression that works
        if ($term->error() !== null) {
            $this->throwStatus(400);
        }
        $workspaceName = $this->personalWorkspace->prepare($contentRepository)->workspaceName;
        $outcomes = $this->replacer->replace($contentRepository, $workspaceName, $term, $matches);

        $last = Replacement::fromOutcomes($workspaceName, $term, $outcomes);
        if ($last !== null) {
            $this->lastReplacement->remember($contentRepository->id, $last);
        }

        $this->view->assignMultiple([
            'report' => $this->presenter->report($contentRepository, $outcomes),
            'workspaceName' => $workspaceName->value,
            'undoId' => $last?->id,
        ]);
    }

    /**
     * Undoes the last replacement, once. Loaded by htmx in place of the results.
     *
     * @param string $id of that replacement, so an older view cannot undo a later one
     */
    public function undoAction(string $id): void
    {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $workspaceName = $this->personalWorkspace->prepare($contentRepository)->workspaceName;
        $last = $this->lastReplacement->find($contentRepository->id, $workspaceName);
        if ($last === null || $last->id !== $id) {
            $this->view->assign('report', null);
            return;
        }
        $this->lastReplacement->forget($contentRepository->id);
        $outcomes = $this->replacer->undo($contentRepository, $workspaceName, $last->changes);

        $this->view->assignMultiple([
            'report' => $this->presenter->report($contentRepository, $outcomes),
            'workspaceName' => $workspaceName->value,
        ]);
    }

    /**
     * Flow protects only unsafe methods against CSRF
     */
    private function requirePost(): void
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }
}
