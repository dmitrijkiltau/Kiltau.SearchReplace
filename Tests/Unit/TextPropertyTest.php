<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Unit;

use Kiltau\SearchReplace\Domain\TextProperty;
use PHPUnit\Framework\TestCase;

class TextPropertyTest extends TestCase
{
    public function testSelectsTextPropertiesAndTheirFormat(): void
    {
        $textField = ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor']];
        $properties = TextProperty::ofNodeType(['properties' => [
            'headline' => ['type' => 'string', 'ui' => ['inlineEditable' => true]],
            'title' => ['type' => 'string', 'ui' => $textField],
            'level' => ['type' => 'string', 'ui' => ['inspector' => ['editor' => 'Some/ToggleEditor']]],
            'image' => ['type' => 'Neos\Media\Domain\Model\ImageInterface', 'ui' => $textField],
            '_hidden' => ['type' => 'string', 'ui' => $textField],
            'slug' => ['type' => 'string', 'ui' => $textField, 'options' => ['searchReplace' => ['enabled' => false]]],
            'note' => ['type' => 'string', 'options' => ['searchReplace' => ['enabled' => true]]],
        ]]);

        self::assertEquals([
            new TextProperty('headline', true),
            new TextProperty('title', false),
            new TextProperty('note', false),
        ], $properties);
    }

    public function testKnowsAPropertyOfTheLinkEditorAsALink(): void
    {
        $link = ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/LinkEditor']];

        self::assertEquals([new TextProperty('target', false, isLink: true)], TextProperty::ofNodeType(['properties' => [
            'target' => ['type' => 'string', 'ui' => $link],
            'off' => ['type' => 'string', 'ui' => $link, 'options' => ['searchReplace' => ['enabled' => false]]],
        ]]));
    }

    public function testReadsTheMaximumLengthAndScope(): void
    {
        [$property] = TextProperty::ofNodeType(['properties' => ['title' => [
            'type' => 'string',
            'scope' => 'nodeAggregate',
            'ui' => ['inspector' => [
                'editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor',
                'editorOptions' => ['maxlength' => 80],
            ]],
            'validation' => ['Neos.Neos/Validation/StringLengthValidator' => ['maximum' => 60]],
        ]]]);

        self::assertSame(60, $property->maximumLength);
        self::assertTrue($property->isShared);
    }

    public function testChecksTheMaximumLength(): void
    {
        $property = new TextProperty('title', false, 5);

        self::assertFalse($property->exceedsMaximumLength('abc', 'äöüäö'));
        self::assertTrue($property->exceedsMaximumLength('abc', 'abcdef'));
        // already too long, and it gets shorter
        self::assertFalse($property->exceedsMaximumLength('abcdefgh', 'abcdefg'));
    }

    public function testCanIgnoreTagsForTheMaximumLength(): void
    {
        $property = new TextProperty('text', true, 5, true);

        self::assertFalse($property->exceedsMaximumLength('', '<strong>a&amp;b</strong>'));
    }
}
