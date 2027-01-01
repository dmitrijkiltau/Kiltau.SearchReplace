<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional;

use Kiltau\SearchReplace\Domain\Change;
use Kiltau\SearchReplace\Domain\Replacement;
use Kiltau\SearchReplace\Service\LastReplacement;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Session\TransientSession;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Utility\ObjectAccess;

class LastReplacementTest extends FunctionalTestCase
{
    public function testIsFoundOnlyForItsContentRepositoryAndWorkspace(): void
    {
        // hands back copies, as a session of a later request does
        $session = new class extends TransientSession {
            public function putData(string $key, mixed $data): void
            {
                parent::putData($key, serialize($data));
            }

            public function getData(string $key): mixed
            {
                $data = parent::getData($key);
                return is_string($data) ? unserialize($data) : null;
            }
        };
        $session->start();
        $store = new LastReplacement();
        ObjectAccess::setProperty($store, 'session', $session, true);
        $repository = ContentRepositoryId::fromString('one');
        $editor = WorkspaceName::fromString('user-editor');
        $replacement = new Replacement('id', $editor->value, 'old', 'new', [new Change('hash', 'node', 'text', 'hash', 'old', 2)]);

        self::assertFalse($store->has($repository));
        $store->remember($repository, $replacement);

        self::assertTrue($store->has($repository));
        self::assertEquals($replacement, $store->find($repository, $editor));
        self::assertNull($store->find($repository, WorkspaceName::fromString('user-other')));
        self::assertNull($store->find(ContentRepositoryId::fromString('two'), $editor));

        $store->forget($repository);

        self::assertFalse($store->has($repository));
        self::assertNull($store->find($repository, $editor));
    }
}
