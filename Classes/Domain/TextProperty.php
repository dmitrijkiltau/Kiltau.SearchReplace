<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A property that is searched: a string property an editor writes inline or into a text field or text area, or, as the
 * address of a link, into the link editor. A property can decide for itself with "options.searchReplace.enabled".
 */
#[Flow\Proxy(false)]
final readonly class TextProperty
{
    private const array TEXT_EDITORS = [
        'Neos.Neos/Inspector/Editors/TextFieldEditor',
        'Neos.Neos/Inspector/Editors/TextAreaEditor',
    ];

    private const string LINK_EDITOR = 'Neos.Neos/Inspector/Editors/LinkEditor';

    /**
     * @param bool $isHtml values written inline are HTML, text fields hold plain text
     * @param int|null $maximumLength the longest value the editor accepts, the content repository does not check it
     * @param bool $lengthIgnoresHtml whether tags count for the maximum length
     * @param bool $isShared the value is the same in every language
     * @param bool $isLink the value is the address of a link, searched only with link targets
     */
    public function __construct(
        public string $name,
        public bool $isHtml,
        public ?int $maximumLength = null,
        public bool $lengthIgnoresHtml = false,
        public bool $isShared = false,
        public bool $isLink = false,
    ) {
    }

    /**
     * @param array<string,mixed> $nodeTypeConfiguration the full configuration of a node type
     * @return list<self>
     */
    public static function ofNodeType(array $nodeTypeConfiguration): array
    {
        $properties = [];
        foreach ($nodeTypeConfiguration['properties'] ?? [] as $name => $configuration) {
            $name = (string)$name;
            if (!is_array($configuration) || ($configuration['type'] ?? 'string') !== 'string' || str_starts_with($name, '_')) {
                continue;
            }
            $isInline = ($configuration['ui']['inlineEditable'] ?? false) === true;
            $editor = $configuration['ui']['inspector']['editor'] ?? null;
            $isLink = !$isInline && $editor === self::LINK_EDITOR;
            $enabled = $configuration['options']['searchReplace']['enabled'] ?? null;
            if (!(is_bool($enabled)
                ? $enabled
                : $isInline || $isLink || in_array($editor, self::TEXT_EDITORS, true))
            ) {
                continue;
            }
            $validator = $configuration['validation']['Neos.Neos/Validation/StringLengthValidator'] ?? [];
            $limits = array_filter(
                [$validator['maximum'] ?? null, $configuration['ui']['inspector']['editorOptions']['maxlength'] ?? null],
                is_numeric(...)
            );
            $properties[] = new self(
                $name,
                $isInline,
                $limits === [] ? null : (int)min($limits),
                (bool)($validator['ignoreHtml'] ?? false),
                ($configuration['scope'] ?? null) === 'nodeAggregate',
                $isLink,
            );
        }
        return $properties;
    }

    /**
     * Whether the new value is too long for the editor. A value that already is may get shorter.
     */
    public function exceedsMaximumLength(string $old, string $new): bool
    {
        return $this->maximumLength !== null
            && $this->length($new) > $this->maximumLength
            && $this->length($new) > $this->length($old);
    }

    private function length(string $value): int
    {
        if ($this->lengthIgnoresHtml) {
            $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return mb_strlen($value);
    }
}
