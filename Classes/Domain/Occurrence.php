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
     */
    public function __construct(
        public int $index,
        public int $start,
        public int $end,
        public string $before,
        public string $text,
        public string $after,
        public bool $crossesFormatting,
    ) {
    }
}
