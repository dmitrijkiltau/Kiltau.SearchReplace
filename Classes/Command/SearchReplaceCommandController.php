<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Command;

use Kiltau\SearchReplace\Domain\InvalidExpression;
use Kiltau\SearchReplace\Domain\Scope;
use Kiltau\SearchReplace\Domain\SearchResult;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Service\ContentAccess;
use Kiltau\SearchReplace\Service\ContentSearch;
use Kiltau\SearchReplace\Service\FilterChoices;
use Kiltau\SearchReplace\Service\PersonalWorkspace;
use Kiltau\SearchReplace\Service\Presenter;
use Kiltau\SearchReplace\Service\Replacer;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use Neos\Flow\I18n\Translator;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\UserService;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Search and replace on the command line, in the personal workspace of a user, never in live
 */
class SearchReplaceCommandController extends CommandController
{
    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected ContentAccess $contentAccess;

    #[Flow\Inject]
    protected ContentSearch $contentSearch;

    #[Flow\Inject]
    protected PersonalWorkspace $personalWorkspace;

    #[Flow\Inject]
    protected FilterChoices $filterChoices;

    #[Flow\Inject]
    protected Presenter $presenter;

    #[Flow\Inject]
    protected Replacer $replacer;

    #[Flow\Inject]
    protected Translator $translator;

    /**
     * Lists the matches in the personal workspace of a user, and changes nothing
     *
     * @param string $user user name, whose workspace is searched with what that user may see
     * @param string $query what to search for
     * @param string|null $replacement show the result of replacing with this
     * @param bool $matchCase upper and lower case are told apart
     * @param bool $wholeWords whole words only
     * @param bool $regex the query is a regular expression, the replacement can use its groups as $1 or ${name}
     * @param bool $linkTargets search the addresses of links too
     * @param string $language only this language, such as de
     * @param string $site only this site, by its node name
     * @param string $page only this page and the pages below it, by its node aggregate id
     * @param string $nodeType only elements of this node type, such as Neos.Neos:Document
     * @param string $contentRepository the id of the content repository
     */
    public function searchCommand(
        string $user,
        string $query,
        ?string $replacement = null,
        bool $matchCase = false,
        bool $wholeWords = false,
        bool $regex = false,
        bool $linkTargets = false,
        string $language = '',
        string $site = '',
        string $page = '',
        string $nodeType = '',
        string $contentRepository = 'default',
    ): void {
        $term = new SearchTerm($query, $replacement ?? '', $matchCase, $wholeWords, $regex, $linkTargets);
        $isReplacing = $replacement !== null;
        $this->inWorkspace(
            $user,
            $term,
            $contentRepository,
            [$language, $site, $page, $nodeType],
            function (ContentRepository $repository, Workspace $workspace, Scope $scope) use ($term, $isReplacing): void {
                $result = $this->contentSearch->search($repository, $workspace->workspaceName, $term, $scope, PHP_INT_MAX);
                foreach ($this->presenter->pages($repository, $workspace->workspaceName, $term, $result, $isReplacing) as $found) {
                    $this->outputPage($found, $found['rows'], $isReplacing);
                }
                $this->outputCount($result);
            }
        );
    }

    /**
     * Replaces every match in the personal workspace of a user
     *
     * Look at the matches with searchreplace:search first. Check and publish the replacements in the workspace module,
     * or discard them there.
     *
     * @param string $user user name, whose workspace is changed with what that user may edit
     * @param string $query what to search for
     * @param string $replacement what to put in its place, empty to delete the matches
     * @param bool $matchCase upper and lower case are told apart
     * @param bool $wholeWords whole words only
     * @param bool $regex the query is a regular expression, the replacement can use its groups as $1 or ${name}
     * @param bool $linkTargets search the addresses of links too
     * @param string $language only this language, such as de
     * @param string $site only this site, by its node name
     * @param string $page only this page and the pages below it, by its node aggregate id
     * @param string $nodeType only elements of this node type, such as Neos.Neos:Document
     * @param string $contentRepository the id of the content repository
     */
    public function replaceCommand(
        string $user,
        string $query,
        string $replacement,
        bool $matchCase = false,
        bool $wholeWords = false,
        bool $regex = false,
        bool $linkTargets = false,
        string $language = '',
        string $site = '',
        string $page = '',
        string $nodeType = '',
        string $contentRepository = 'default',
    ): void {
        $term = new SearchTerm($query, $replacement, $matchCase, $wholeWords, $regex, $linkTargets);
        $this->inWorkspace(
            $user,
            $term,
            $contentRepository,
            [$language, $site, $page, $nodeType],
            function (ContentRepository $repository, Workspace $workspace, Scope $scope) use ($term): void {
                $result = $this->contentSearch->search($repository, $workspace->workspaceName, $term, $scope, PHP_INT_MAX);
                $ids = [];
                foreach ($this->presenter->pages($repository, $workspace->workspaceName, $term, $result, true) as $found) {
                    $rows = [];
                    foreach ($found['rows'] as $row) {
                        if ($row['id'] === null) {
                            $rows[] = $row;
                        } else {
                            $ids[] = $row['id'];
                        }
                    }
                    // what cannot be replaced is listed, so it can be changed by hand
                    $this->outputPage($found, $rows, true);
                }
                $this->outputCount($result);
                $report = $this->presenter->report(
                    $repository,
                    $this->replacer->replace($repository, $workspace->workspaceName, $term, $ids)
                );
                foreach ($report['pages'] as $changed) {
                    foreach ($changed['skipped'] as $skipped) {
                        $this->output(OutputFormatter::escape($this->clean(sprintf(
                            'Skipped %s, %s: %s (%d)',
                            $changed['label'] ?? $this->translate('report.unknownPage'),
                            $skipped['element'],
                            $this->translate('skipped.' . $skipped['reason']),
                            $skipped['count'],
                        ))) . PHP_EOL);
                    }
                }
                $this->outputLine('Replaced matches: %d, in the workspace "%s".', [$report['replaced'], $workspace->workspaceName->value]);
            }
        );
    }

    /**
     * Checks the arguments, then runs with the workspace of the user and what that user may see
     *
     * @param array{string,string,string,string} $filters language, site, page and node type, empty for all
     * @param \Closure(ContentRepository, Workspace, Scope): void $do
     */
    private function inWorkspace(string $username, SearchTerm $term, string $contentRepositoryId, array $filters, \Closure $do): void
    {
        if ($term->isEmpty()) {
            $this->fail('The query must not be empty.');
        }
        $error = $term->error();
        if ($error !== null) {
            $this->fail('The regular expression cannot be used: ' . $error);
        }
        $user = $this->userService->getUser($username) ?? $this->fail(sprintf('There is no user "%s".', $username));
        $repository = $this->contentRepositoryRegistry->get(ContentRepositoryId::fromString($contentRepositoryId));

        try {
            $this->contentAccess->actingAs($user, function () use ($repository, $user, $filters, $do): void {
                $workspace = $this->personalWorkspace->prepare($repository, $user);
                $scope = $this->scope($repository, $workspace, ...$filters);
                if ($workspace->status === WorkspaceStatus::OUTDATED) {
                    $this->outputLine('<comment>The workspace is outdated, what others published since is not searched.</comment>');
                }
                $do($repository, $workspace, $scope);
            });
        } catch (InvalidExpression $exception) {
            $this->fail('The regular expression cannot be used: ' . $exception->getMessage());
        }
    }

    private function scope(
        ContentRepository $contentRepository,
        Workspace $workspace,
        string $language,
        string $site,
        string $page,
        string $nodeType,
    ): Scope {
        $dimension = null;
        if ($language !== '') {
            foreach ($this->contentAccess->dimensions($contentRepository) as $hash => $point) {
                if (in_array($language, $point->coordinates, true)) {
                    $dimension = $hash;
                    break;
                }
            }
            $dimension ?? $this->fail(sprintf('There is no language "%s".', $language));
        }
        if ($site !== '') {
            $names = [];
            foreach ($this->siteRepository->findAll() as $entry) {
                $names[] = $entry->getNodeName()->value;
            }
            if (!in_array($site, $names, true)) {
                $this->fail(sprintf('There is no site "%s". Sites: %s', $site, implode(', ', $names)));
            }
        }
        if ($page !== '' && $this->filterChoices->page($contentRepository, $workspace->workspaceName, $page) === null) {
            $this->fail(sprintf('There is no page "%s".', $page));
        }
        if ($nodeType !== '' && !$contentRepository->getNodeTypeManager()->hasNodeType($nodeType)) {
            $this->fail(sprintf('There is no node type "%s".', $nodeType));
        }
        return new Scope(
            $dimension,
            $site === '' ? null : $site,
            $page === '' ? null : NodeAggregateId::fromString($page),
            $nodeType === '' ? null : NodeTypeName::fromString($nodeType),
        );
    }

    /**
     * @param array<string,mixed> $page as Presenter::pages() returns it
     * @param list<array<string,mixed>> $rows of that page to list
     */
    private function outputPage(array $page, array $rows, bool $isReplacing): void
    {
        if ($rows === []) {
            return;
        }
        $title = $page['label'] . ($page['language'] === null ? '' : ' [' . $page['language'] . ']');
        $this->outputLine('<b>%s</b>', [OutputFormatter::escape($this->clean($title))]);
        foreach ($rows as $row) {
            $match = $isReplacing && $row['problem'] === null
                ? '[' . $row['text'] . ' -> ' . $row['replacement'] . ']'
                : '[' . $row['text'] . ']';
            $line = '  ' . $row['element']
                . ($row['isLink'] ? ' (' . $this->translate('link') . ($row['linkText'] ? ' "' . $row['linkText'] . '"' : '') . ')' : '')
                . ': ' . $row['before'] . $match . $row['after']
                . ($row['note'] === null ? '' : ' - ' . $this->translate('note.' . $row['note'], [$row['maximumLength']]));
            // not outputLine(), which takes the text for a format and wraps it
            $this->output(OutputFormatter::escape($this->clean($line)) . PHP_EOL);
        }
    }

    private function outputCount(SearchResult $result): void
    {
        $this->outputLine('Matches: %d, pages: %d.', [$result->count, count($result->pages)]);
    }

    /**
     * Content cannot control the terminal
     */
    private function clean(string $text): string
    {
        return preg_replace('/\p{Cc}+/u', ' ', $text) ?? '';
    }

    /**
     * @param list<mixed> $arguments
     */
    private function translate(string $id, array $arguments = []): string
    {
        return $this->translator->translateById($id, $arguments, null, null, 'Main', 'Kiltau.SearchReplace') ?? $id;
    }

    private function fail(string $message): never
    {
        $this->outputLine('<error>%s</error>', [OutputFormatter::escape($this->clean($message))]);
        $this->quit(1);
    }
}
