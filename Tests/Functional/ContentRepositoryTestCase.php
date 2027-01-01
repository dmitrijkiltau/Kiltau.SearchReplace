<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional;

use GuzzleHttp\Psr7\ServerRequest;
use Kiltau\SearchReplace\Tests\Functional\Fixtures\AuthProvider;
use Kiltau\SearchReplace\Tests\Functional\Fixtures\AuthProviderFactory;
use Kiltau\SearchReplace\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateRootWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Utility\ObjectAccess;

/**
 * A content repository of its own in the testing database, with the languages "en" and "de". The live workspace has a
 * site with the text elements "first" and "second" in both languages.
 */
abstract class ContentRepositoryTestCase extends FunctionalTestCase
{
    protected const string LANGUAGE_EN = 'en';
    protected const string LANGUAGE_DE = 'de';

    protected ContentRepository $contentRepository;

    /** @var array<string,mixed> */
    private array $originalSettings;

    protected function setUp(): void
    {
        parent::setUp();
        // authorization checks are off, but reading content still asks for the roles of the request
        $this->securityContext->setRequest(ActionRequest::fromHttpRequest(
            new ServerRequest('GET', 'http://localhost/')
        ));
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $this->originalSettings = $this->objectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.ContentRepositoryRegistry');
        $id = ContentRepositoryId::fromString('sr_test');
        $registry->injectSettings($this->settings($id));
        $registry->resetFactoryInstance($id);
        AuthProvider::$denied = AuthProvider::$failing = [];

        $maintainer = $registry->buildService($id, new ContentRepositoryMaintainerFactory());
        $error = $maintainer->setUp() ?? $maintainer->prune();
        self::assertNull($error, $error?->getMessage() ?? '');
        $this->contentRepository = $registry->get($id);
        $this->createContent();
    }

    protected function tearDown(): void
    {
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->injectSettings($this->originalSettings);
        $registry->resetFactoryInstance($this->contentRepository->id);
        AuthProvider::$denied = AuthProvider::$failing = [];
        $this->tearDownWithoutDroppingTheDatabase();
    }

    /**
     * Flow drops the whole database after each test if a "path" is set, which is meant for SQLite. The tables of the
     * migrations would have to be created again every time.
     */
    private function tearDownWithoutDroppingTheDatabase(): void
    {
        $persistenceManager = $this->objectManager->get(PersistenceManagerInterface::class);
        $settings = ObjectAccess::getProperty($persistenceManager, 'settings', true);
        $withoutPath = $settings;
        $withoutPath['backendOptions']['path'] = null;
        ObjectAccess::setProperty($persistenceManager, 'settings', $withoutPath, true);
        try {
            parent::tearDown();
        } finally {
            ObjectAccess::setProperty($persistenceManager, 'settings', $settings, true);
        }
    }

    protected function dimension(string $language): DimensionSpacePoint
    {
        return DimensionSpacePoint::fromArray(['language' => $language]);
    }

    protected function handle(CommandInterface $command): void
    {
        $this->contentRepository->handle($command);
    }

    /**
     * @param array<string,string> $values
     */
    protected function setProperties(WorkspaceName $workspaceName, string $node, string $language, array $values): void
    {
        $this->handle(SetNodeProperties::create(
            $workspaceName,
            NodeAggregateId::fromString($node),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension($language)),
            PropertyValuesToWrite::fromArray($values),
        ));
    }

    protected function property(WorkspaceName $workspaceName, string $node, string $language, string $property): mixed
    {
        return $this->contentRepository->getContentGraph($workspaceName)
            ->getSubgraph($this->dimension($language), VisibilityConstraints::createEmpty())
            ->findNodeById(NodeAggregateId::fromString($node))
            ?->getProperty($property);
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(ContentRepositoryId $id): array
    {
        $settings = $this->originalSettings;
        $repository = $settings['presets']['default'];
        // nothing of the installation takes part, so the tests run the same everywhere
        $repository['projections'] = [];
        $repository['commandHooks'] = [];
        $repository['contentGraphProjection']['catchUpHooks'] = [];
        $repository['nodeTypeManager'] = ['factoryObjectName' => NodeTypeManagerFactory::class];
        $repository['authProvider'] = ['factoryObjectName' => AuthProviderFactory::class];
        $repository['contentDimensions'] = [
            'language' => ['values' => [self::LANGUAGE_EN => [], self::LANGUAGE_DE => []]],
        ];
        $settings['contentRepositories'] = [$id->value => $repository];
        return $settings;
    }

    private function createContent(): void
    {
        $live = WorkspaceName::forLive();
        $english = OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_EN));
        $german = OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension(self::LANGUAGE_DE));
        $sites = NodeAggregateId::fromString('sites');
        $site = NodeAggregateId::fromString('site');

        $this->handle(CreateRootWorkspace::create($live, ContentStreamId::create()));
        $this->handle(CreateRootNodeAggregateWithNode::create($live, $sites, NodeTypeNameFactory::forSites()));
        $this->handle(CreateNodeAggregateWithNode::create(
            $live,
            $site,
            NodeTypeName::fromString('Neos.Neos:Site'),
            $english,
            $sites,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['title' => 'Home']),
        )->withNodeName(NodeName::fromString('site')));
        foreach (['first', 'second'] as $node) {
            $this->handle(CreateNodeAggregateWithNode::create(
                $live,
                NodeAggregateId::fromString($node),
                NodeTypeName::fromString(NodeTypeManagerFactory::TEXT),
                $english,
                $site,
            ));
        }
        foreach (['site', 'first', 'second'] as $node) {
            $this->handle(CreateNodeVariant::create($live, NodeAggregateId::fromString($node), $english, $german));
        }
    }
}
