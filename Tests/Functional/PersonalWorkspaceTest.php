<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Kiltau\SearchReplace\Service\PersonalWorkspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Core\Booting\Scripts;
use Neos\Flow\Security\Context;
use Neos\Flow\Utility\Algorithms;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\Repository\WorkspaceMetadataAndRoleRepository;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\SoftRemoval\SoftRemovalGarbageCollector;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

class PersonalWorkspaceTest extends ContentRepositoryTestCase
{
    private PersonalWorkspace $personalWorkspace;

    private UserService $originalUserService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // an aborted run leaves tables without a migration history, which the migrations fail on
        (new SchemaTool(self::$bootstrap->getObjectManager()->get(EntityManagerInterface::class)))->dropDatabase();
        // workspaces have owners and roles in tables that only the migrations create
        $settings = self::$bootstrap->getObjectManager()->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.Flow');
        Scripts::executeCommand('neos.flow:doctrine:migrate', $settings, false);

        self::setUpWorkspaceService();
    }

    /**
     * The workspace service needs the garbage collector, for which Neos configures a clock of
     * neos/contentrepository-testsuite in tests. None of these tests collects garbage, so a service with an empty
     * collector saves the dependency on that package.
     */
    private static function setUpWorkspaceService(): void
    {
        $objectManager = self::$bootstrap->getObjectManager();
        $objectManager->setInstance(WorkspaceService::class, new WorkspaceService(
            $objectManager->get(ContentRepositoryRegistry::class),
            $objectManager->get(WorkspaceMetadataAndRoleRepository::class),
            $objectManager->get(UserService::class),
            $objectManager->get(ContentRepositoryAuthorizationService::class),
            $objectManager->get(Context::class),
            (new \ReflectionClass(SoftRemovalGarbageCollector::class))->newInstanceWithoutConstructor(),
            null,
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // pruning the repository leaves owners and roles of its workspaces behind
        $connection = $this->objectManager->get(Connection::class);
        foreach (['neos_neos_workspace_metadata', 'neos_neos_workspace_role'] as $table) {
            $connection->delete($table, ['content_repository_id' => $this->contentRepository->id->value]);
        }
        // a user that is not in the database is enough, the workspace only keeps the id
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(UserId::fromString(Algorithms::generateUUID()));
        $user->method('getLabel')->willReturn('Editor');
        $userService = $this->createStub(UserService::class);
        $userService->method('getCurrentUser')->willReturn($user);

        $this->originalUserService = $this->objectManager->get(UserService::class);
        $this->personalWorkspace = $this->objectManager->get(PersonalWorkspace::class);
        $this->inject($this->personalWorkspace, 'userService', $userService);
    }

    protected function tearDown(): void
    {
        $this->inject($this->personalWorkspace, 'userService', $this->originalUserService);
        parent::tearDown();
    }

    private function changeLive(): void
    {
        $this->setProperties(WorkspaceName::forLive(), 'first', 'en', ['text' => 'published by someone else']);
    }

    public function testCreatesAWorkspaceOfTheUserOnTopOfLive(): void
    {
        $workspace = $this->personalWorkspace->prepare($this->contentRepository);

        self::assertFalse($workspace->workspaceName->isLive());
        self::assertTrue($workspace->baseWorkspaceName?->isLive());
        self::assertEquals($workspace->workspaceName, $this->personalWorkspace->prepare($this->contentRepository)->workspaceName);
    }

    public function testUpdatesAnOutdatedWorkspaceWithoutChanges(): void
    {
        $this->personalWorkspace->prepare($this->contentRepository);
        $this->changeLive();

        $workspace = $this->personalWorkspace->prepare($this->contentRepository);

        self::assertSame(WorkspaceStatus::UP_TO_DATE, $workspace->status);
        self::assertSame('published by someone else', $this->property($workspace->workspaceName, 'first', 'en', 'text'));
    }

    public function testLeavesAnOutdatedWorkspaceWithChangesAlone(): void
    {
        $name = $this->personalWorkspace->prepare($this->contentRepository)->workspaceName;
        $this->setProperties($name, 'second', 'en', ['text' => 'not yet published']);
        $this->changeLive();

        $workspace = $this->personalWorkspace->prepare($this->contentRepository);

        self::assertSame(WorkspaceStatus::OUTDATED, $workspace->status);
        self::assertNull($this->property($name, 'first', 'en', 'text'));
        self::assertSame('not yet published', $this->property($name, 'second', 'en', 'text'));
    }
}
