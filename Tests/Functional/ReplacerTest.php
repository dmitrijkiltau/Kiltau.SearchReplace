<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional;

use Kiltau\SearchReplace\Domain\Outcome;
use Kiltau\SearchReplace\Domain\Replacement;
use Kiltau\SearchReplace\Domain\Scope;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\Selection;
use Kiltau\SearchReplace\Domain\Skipped;
use Kiltau\SearchReplace\Service\ContentSearch;
use Kiltau\SearchReplace\Service\Replacer;
use Kiltau\SearchReplace\Tests\Functional\Fixtures\AuthProvider;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Command\RemoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\PublishWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateWorkspace;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;

class ReplacerTest extends ContentRepositoryTestCase
{
    private WorkspaceName $workspace;

    private WorkspaceName $live;

    protected function setUp(): void
    {
        parent::setUp();
        $this->live = WorkspaceName::forLive();
        $this->workspace = WorkspaceName::fromString('user-editor');
    }

    /**
     * Values go into live first, then the workspace of the editor is created on top
     *
     * @param array<string,array<string,array<string,string>>> $values by node and language
     */
    private function given(array $values): void
    {
        foreach ($values as $node => $languages) {
            foreach ($languages as $language => $properties) {
                $this->setProperties($this->live, $node, $language, $properties);
            }
        }
        $this->handle(CreateWorkspace::create($this->workspace, $this->live, ContentStreamId::create()));
    }

    /**
     * The ids the preview offers, as its check boxes send them
     *
     * @return list<string>
     */
    private function previewIds(SearchTerm $term, ?string $language = null): array
    {
        $result = $this->objectManager->get(ContentSearch::class)->search(
            $this->contentRepository,
            $this->workspace,
            $term,
            new Scope($language === null ? null : $this->dimension($language)->hash),
        );
        $ids = [];
        foreach ($result->pages as $page) {
            foreach ($page->values as $value) {
                foreach ($value->occurrences as $occurrence) {
                    $ids[] = Selection::id(
                        $page->dimension->hash,
                        $value->node->aggregateId->value,
                        $value->property->name,
                        $value->value,
                        $occurrence->index,
                    );
                }
            }
        }
        return $ids;
    }

    /**
     * @param list<string> $ids
     * @return array<string,Skipped|null> by node, property and language
     */
    private function replace(SearchTerm $term, array $ids): array
    {
        return $this->byValue($this->replacer()->replace($this->contentRepository, $this->workspace, $term, $ids));
    }

    /**
     * Replaces every match of the preview
     */
    private function replaceAll(SearchTerm $term): Replacement
    {
        $outcomes = $this->replacer()->replace($this->contentRepository, $this->workspace, $term, $this->previewIds($term));
        $replacement = Replacement::fromOutcomes($this->workspace, $term, $outcomes);
        self::assertNotNull($replacement);
        return $replacement;
    }

    /**
     * @return array<string,Skipped|null> by node, property and language
     */
    private function undo(Replacement $replacement): array
    {
        return $this->byValue($this->replacer()->undo($this->contentRepository, $this->workspace, $replacement->changes));
    }

    private function replacer(): Replacer
    {
        return $this->objectManager->get(Replacer::class);
    }

    /**
     * @param list<Outcome> $outcomes
     * @return array<string,Skipped|null>
     */
    private function byValue(array $outcomes): array
    {
        $result = [];
        foreach ($outcomes as $outcome) {
            $result[$this->key($outcome)] = $outcome->skipped;
        }
        ksort($result);
        return $result;
    }

    private function key(Outcome $outcome): string
    {
        return implode('.', [
            $outcome->node?->aggregateId->value ?? 'gone',
            $outcome->propertyName,
            $outcome->dimension->coordinates['language'],
        ]);
    }

    public function testChangesTheWorkspaceAndNeverLive(): void
    {
        $this->given(['first' => ['en' => ['text' => '<p>old name</p>']]]);
        $term = new SearchTerm('old', 'new');

        $outcomes = $this->replace($term, $this->previewIds($term));

        self::assertSame(['first.text.en' => null], $outcomes);
        self::assertSame('<p>new name</p>', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('<p>old name</p>', $this->property($this->live, 'first', 'en', 'text'));
    }

    public function testReplacesOnlyTheChosenMatches(): void
    {
        $this->given([
            'first' => ['en' => ['text' => 'old old old']],
            'second' => ['en' => ['text' => 'old']],
        ]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);

        $this->replace($term, [$ids[0], $ids[2]]);

        self::assertSame('new old new', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('old', $this->property($this->workspace, 'second', 'en', 'text'));
    }

    public function testReplacesOnlyTheChosenLanguage(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old'], 'de' => ['text' => 'old']]]);
        $term = new SearchTerm('old', 'new');

        $outcomes = $this->replace($term, $this->previewIds($term, self::LANGUAGE_DE));

        self::assertSame(['first.text.de' => null], $outcomes);
        self::assertSame('new', $this->property($this->workspace, 'first', 'de', 'text'));
        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'text'));
    }

    public function testListsAValueSharedByAllLanguagesOnceAndChangesItEverywhere(): void
    {
        $this->given(['first' => ['en' => ['keyword' => 'old']]]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);

        self::assertCount(1, $ids);
        $this->replace($term, $ids);

        self::assertSame('new', $this->property($this->workspace, 'first', 'en', 'keyword'));
        self::assertSame('new', $this->property($this->workspace, 'first', 'de', 'keyword'));
    }

    public function testSkipsAValueThatChangedSinceThePreview(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']]]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);
        $this->setProperties($this->workspace, 'first', 'en', ['text' => 'old, edited meanwhile']);

        $outcomes = $this->replace($term, $ids);

        self::assertSame(['first.text.en' => Skipped::Changed], $outcomes);
        self::assertSame('old, edited meanwhile', $this->property($this->workspace, 'first', 'en', 'text'));
    }

    public function testReportsANodeRemovedSinceThePreview(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']]]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);
        $this->handle(RemoveNodeAggregate::create(
            $this->workspace,
            NodeAggregateId::fromString('first'),
            $this->dimension(self::LANGUAGE_EN),
            NodeVariantSelectionStrategy::STRATEGY_ALL_VARIANTS,
        ));

        self::assertSame(['gone.text.en' => Skipped::Missing], $this->replace($term, $ids));
    }

    public function testKeepsAValueThatWouldGetTooLong(): void
    {
        $this->given(['first' => ['en' => ['short' => 'old', 'text' => 'old']]]);
        $term = new SearchTerm('old', 'much too long');

        $outcomes = $this->replace($term, $this->previewIds($term));

        self::assertSame(['first.short.en' => Skipped::TooLong, 'first.text.en' => null], $outcomes);
        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'short'));
        self::assertSame('much too long', $this->property($this->workspace, 'first', 'en', 'text'));
    }

    public function testADeniedNodeDoesNotStopTheOthers(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']], 'second' => ['en' => ['text' => 'old']]]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);
        AuthProvider::$denied = ['first'];

        $outcomes = $this->replace($term, $ids);

        self::assertSame(['first.text.en' => Skipped::Denied, 'second.text.en' => null], $outcomes);
        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('new', $this->property($this->workspace, 'second', 'en', 'text'));
    }

    public function testAFailingNodeDoesNotStopTheOthers(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']], 'second' => ['en' => ['text' => 'old']]]);
        $term = new SearchTerm('old', 'new');
        $ids = $this->previewIds($term);
        AuthProvider::$failing = ['first'];

        $outcomes = $this->replace($term, $ids);

        self::assertSame(['first.text.en' => Skipped::Failed, 'second.text.en' => null], $outcomes);
        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('new', $this->property($this->workspace, 'second', 'en', 'text'));
    }

    public function testUndoPutsBackThePreviousValuesInTheWorkspace(): void
    {
        $this->given([
            'first' => ['en' => ['text' => '<p>old <strong>old</strong></p>'], 'de' => ['text' => 'old']],
            'second' => ['en' => ['text' => 'old']],
        ]);
        $replacement = $this->replaceAll(new SearchTerm('old', 'new'));
        self::assertSame(4, $replacement->count());

        $outcomes = $this->undo($replacement);

        self::assertSame(['first.text.de' => null, 'first.text.en' => null, 'second.text.en' => null], $outcomes);
        self::assertSame('<p>old <strong>old</strong></p>', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('old', $this->property($this->workspace, 'first', 'de', 'text'));
        self::assertSame('old', $this->property($this->workspace, 'second', 'en', 'text'));
    }

    public function testUndoKeepsAValueThatChangedSinceTheReplacement(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']], 'second' => ['en' => ['text' => 'old']]]);
        $replacement = $this->replaceAll(new SearchTerm('old', 'new'));
        $this->setProperties($this->workspace, 'first', 'en', ['text' => 'new, edited meanwhile']);

        $outcomes = $this->undo($replacement);

        self::assertSame(['first.text.en' => Skipped::Changed, 'second.text.en' => null], $outcomes);
        self::assertSame('new, edited meanwhile', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('old', $this->property($this->workspace, 'second', 'en', 'text'));
    }

    public function testUndoChangesASharedValueInEveryLanguage(): void
    {
        $this->given(['first' => ['en' => ['keyword' => 'old']]]);
        $replacement = $this->replaceAll(new SearchTerm('old', 'new'));

        $this->undo($replacement);

        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'keyword'));
        self::assertSame('old', $this->property($this->workspace, 'first', 'de', 'keyword'));
    }

    public function testUndoAfterPublishingChangesTheWorkspaceOnly(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']]]);
        $replacement = $this->replaceAll(new SearchTerm('old', 'new'));
        $this->handle(PublishWorkspace::create($this->workspace));

        self::assertSame(['first.text.en' => null], $this->undo($replacement));
        self::assertSame('old', $this->property($this->workspace, 'first', 'en', 'text'));
        self::assertSame('new', $this->property($this->live, 'first', 'en', 'text'));
    }

    public function testUndoReportsWhatItCannotRestore(): void
    {
        $this->given(['first' => ['en' => ['text' => 'old']], 'second' => ['en' => ['text' => 'old']]]);
        $replacement = $this->replaceAll(new SearchTerm('old', 'new'));
        AuthProvider::$denied = ['first'];
        $this->handle(RemoveNodeAggregate::create(
            $this->workspace,
            NodeAggregateId::fromString('second'),
            $this->dimension(self::LANGUAGE_EN),
            NodeVariantSelectionStrategy::STRATEGY_ALL_VARIANTS,
        ));

        $outcomes = $this->undo($replacement);

        self::assertSame(['first.text.en' => Skipped::Denied, 'gone.text.en' => Skipped::Missing], $outcomes);
        self::assertSame('new', $this->property($this->workspace, 'first', 'en', 'text'));
    }

    public function testOnlyWhatWasReplacedCanBeUndone(): void
    {
        $this->given(['first' => ['en' => ['short' => 'old', 'text' => 'old']]]);

        $replacement = $this->replaceAll(new SearchTerm('old', 'much too long'));

        self::assertSame(['text'], array_column($replacement->changes, 'propertyName'));
    }
}
