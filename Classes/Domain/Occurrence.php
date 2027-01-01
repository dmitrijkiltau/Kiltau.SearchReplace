<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * One match in one value
 */
#[Flow\Proxy(false)]
final readonly class Occurrence
{
    /**
     * @param int $start byte offset in the value
     * @param int $end byte offset in the value, behind the match
     * @param string $before visible text in front of the match
     * @param string $text the matched text as it is visible
     * @param string $after visible text behind the match
     * @param bool $crossesFormatting part of the match is formatted differently, so it cannot be replaced
     * @param string $replacement what takes its place, as it is visible
     * @param string $written what takes its place in the value
     * @param bool $isLink the match is in the address of a link
     * @param string|null $linkText the text of that link, NULL if the value is the address
     */
    public function __construct(
        public int $index,
        public int $start,
        public int $end,
        public string $before,
        public string $text,
        public string $after,
        public bool $crossesFormatting,
        public string $replacement = '',
        public string $written = '',
        public bool $isLink = false,
        public ?string $linkText = null,
    ) {
    }
}
