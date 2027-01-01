<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Factory\NodeTypeManager\NodeTypeManagerFactoryInterface;

/**
 * The node types of the test repository, independent of those of the installation
 */
class NodeTypeManagerFactory implements NodeTypeManagerFactoryInterface
{
    public const string TEXT = 'Kiltau.SearchReplace:Test.Text';

    public function build(ContentRepositoryId $contentRepositoryId, array $options): NodeTypeManager
    {
        $textField = ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor']];
        return NodeTypeManager::createFromArrayConfiguration([
            'Neos.ContentRepository:Root' => [],
            'Neos.Neos:Sites' => ['superTypes' => ['Neos.ContentRepository:Root' => true]],
            'Neos.Neos:Document' => ['properties' => ['title' => ['type' => 'string', 'ui' => $textField]]],
            'Neos.Neos:Site' => ['superTypes' => ['Neos.Neos:Document' => true]],
            self::TEXT => [
                'properties' => [
                    'text' => ['type' => 'string', 'ui' => ['inlineEditable' => true]],
                    'short' => [
                        'type' => 'string',
                        'ui' => $textField,
                        'validation' => ['Neos.Neos/Validation/StringLengthValidator' => ['maximum' => 10]],
                    ],
                    'keyword' => ['type' => 'string', 'scope' => 'nodeAggregate', 'ui' => $textField],
                ],
            ],
        ]);
    }
}
