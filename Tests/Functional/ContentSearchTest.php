<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional;

use Kiltau\SearchReplace\Domain\Scope;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\Selection;
use Kiltau\SearchReplace\Domain\Skipped;
use Kiltau\SearchReplace\Service\ContentSearch;
use Kiltau\SearchReplace\Service\FilterChoices;
use Kiltau\SearchReplace\Service\Replacer;
use Kiltau\SearchReplace\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;

class ContentSearchTest extends ContentRepositoryTestCase
{
    private WorkspaceName $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        // a page below the site, with a text of its own
        $this->create('about', 'Neos.Neos:Document', 'site', ['title' => 'About old']);
        $this->create('inner', NodeTypeManagerFactory::TEXT, 'about', ['text' => 'old']);
        $this->setProperties(WorkspaceName::forLive(), 'first', 'en', ['text' => 'old']);
        $this->setProperties(WorkspaceName::forLive(), 'second', 'en', ['link' => 'https://old.example']);
        $this->workspace = WorkspaceName::fromString('user-editor');
        $this->handle(CreateWorkspace::create($this->workspace, WorkspaceName::forLive(), ContentStreamId::create()));
    }

    public function testSearchesEverythingWithoutAScope(): void
    {
        self::assertSame(['first.text', 'about.title', 'inner.text'], $this->found(new SearchTerm('old')));
    }

    public function testCanBeLimitedToAPageAndThoseBelowIt(): void
    {
        $scope = new Scope(page: NodeAggregateId::fromString('about'));

        self::assertSame(['about.title', 'inner.text'], $this->found(new SearchTerm('old'), $scope));
        self::assertSame([], $this->found(new SearchTerm('old'), new Scope(page: NodeAggregateId::fromString('sites'))));
    }

    public function testCanBeLimitedToANodeType(): void
    {
        $texts = new Scope(nodeType: NodeTypeName::fromString(NodeTypeManagerFactory::TEXT));
        // a site is a document too
        $documents = new Scope(nodeType: NodeTypeName::fromString('Neos.Neos:Document'));

        self::assertSame(['first.text', 'inner.text'], $this->found(new SearchTerm('old'), $texts));
        self::assertSame(['about.title'], $this->found(new SearchTerm('old'), $documents));
    }

    public function testListsThePagesAsATree(): void
    {
        $tree = $this->choices()->pageTree($this->contentRepository, $this->workspace);

        self::assertSame(['site', 'about'], array_keys($tree['pages']));
        self::assertStringStartsWith("\u{00A0}", $tree['pages']['about']);
        self::assertFalse($tree['hasMore']);
    }

    public function testListsOnlyTheFirstPagesOfALargeSite(): void
    {
        for ($i = 0; $i < FilterChoices::PAGE_LIMIT; $i++) {
            $this->setUpPage('page-' . $i, 'Page ' . $i);
        }

        $tree = $this->choices()->pageTree($this->contentRepository, $this->workspace);
        $found = $this->choices()->findPages($this->contentRepository, $this->workspace, 'PAGE');

        self::assertCount(FilterChoices::PAGE_LIMIT, $tree['pages']);
        self::assertTrue($tree['hasMore']);
        self::assertCount(FilterChoices::PAGE_LIMIT, $found['pages']);
        self::assertFalse($found['hasMore']);
    }

    public function testFindsPagesByTheirTitle(): void
    {
        $found = $this->choices()->findPages($this->contentRepository, $this->workspace, 'bout');

        self::assertSame(['about' => 'About old · Home'], $found['pages']);
        // not wildcards
        foreach (['%', '_', 'b%t'] as $pattern) {
            self::assertSame([], $this->choices()->findPages($this->contentRepository, $this->workspace, $pattern)['pages']);
        }
    }

    public function testKnowsOnlyPagesOfASite(): void
    {
        $page = fn (string $id) => $this->choices()->page($this->contentRepository, $this->workspace, $id);

        self::assertSame('About old · Home', $page('about')['label'] ?? null);
        // an element, the root of all sites, and what is not an id
        self::assertSame([null, null, null], [$page('first'), $page('sites'), $page('No Id')]);
    }

    public function testTellsPageTypesFromContentTypes(): void
    {
        $types = $this->choices()->nodeTypes($this->contentRepository);

        self::assertSame(['Neos.Neos:Document', 'Neos.Neos:Site'], array_keys($types['document']));
        self::assertSame([NodeTypeManagerFactory::TEXT], array_keys($types['content']));
    }

    private function choices(): FilterChoices
    {
        return $this->objectManager->get(FilterChoices::class);
    }

    /**
     * A page in the workspace of the editor
     */
    private function setUpPage(string $node, string $title): void
    {
        $this->create($node, 'Neos.Neos:Document', 'site', ['title' => $title], $this->workspace);
    }

    public function testFindsAndReplacesLinkTargetsOnlyWhenAskedFor(): void
    {
        $term = new SearchTerm('old.example', 'new.example', linkTargets: true);

        self::assertSame(['second.link'], $this->found($term));
        $this->replace($term, 'second', 'link', 'https://old.example');
        self::assertSame('https://new.example', $this->property($this->workspace, 'second', 'en', 'link'));
    }

    public function testRefusesALinkThatWouldRunCode(): void
    {
        $term = new SearchTerm('https:', 'javascript:', linkTargets: true);

        self::assertSame([Skipped::UnsafeLink], $this->replace($term, 'second', 'link', 'https://old.example'));
        self::assertSame('https://old.example', $this->property($this->workspace, 'second', 'en', 'link'));
    }

    /**
     * @param array<string,string> $values
     */
    private function create(string $node, string $nodeType, string $parent, array $values, ?WorkspaceName $workspaceName = null): void
    {
        $this->handle(CreateNodeAggregateWithNode::create(
            $workspaceName ?? WorkspaceName::forLive(),
            NodeAggregateId::fromString($node),
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN)),
            NodeAggregateId::fromString($parent),
            initialPropertyValues: PropertyValuesToWrite::fromArray($values),
        ));
    }

    /**
     * @return list<string> node and property of each value with a match, in English
     */
    private function found(SearchTerm $term, Scope $scope = new Scope()): array
    {
        $result = $this->objectManager->get(ContentSearch::class)
            ->search($this->contentRepository, $this->workspace, $term, $scope);
        $found = [];
        foreach ($result->pages as $page) {
            foreach ($page->values as $value) {
                $found[] = $value->node->aggregateId->value . '.' . $value->property->name;
            }
        }
        return $found;
    }

    /**
     * Replaces the first match of one English value
     *
     * @return list<Skipped|null>
     */
    private function replace(SearchTerm $term, string $node, string $property, string $value): array
    {
        $id = Selection::id($this->dimension(self::LANGUAGE_EN)->hash, $node, $property, $value, 0);
        return array_column($this->objectManager->get(Replacer::class)
            ->replace($this->contentRepository, $this->workspace, $term, [$id]), 'skipped');
    }
}
