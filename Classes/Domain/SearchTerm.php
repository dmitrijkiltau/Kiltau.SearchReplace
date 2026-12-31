<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * What is searched for, and what it is replaced with
 */
#[Flow\Proxy(false)]
final readonly class SearchTerm
{
    public function __construct(
        public string $query,
        public string $replacement = '',
        public bool $matchCase = false,
        public bool $wholeWords = false,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->query === '';
    }

    /**
     * For the visible text, in which a non-breaking space is a space
     */
    public function pattern(): string
    {
        $pattern = preg_quote(str_replace("\u{00A0}", ' ', $this->query), '/');
        if ($this->wholeWords) {
            $pattern = '(?<![\p{L}\p{M}\p{N}_])' . $pattern . '(?![\p{L}\p{M}\p{N}_])';
        }
        return '/' . $pattern . '/u' . ($this->matchCase ? '' : 'i');
    }
}
