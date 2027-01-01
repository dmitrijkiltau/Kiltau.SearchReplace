<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;

/**
 * What one replacement changed, as long as it can be undone
 */
#[Flow\Proxy(false)]
final readonly class Replacement
{
    /**
     * @param string $id tells this replacement from a later one
     * @param string $workspaceName as a string, since names only equal themselves, which one from the session does not
     * @param list<Change> $changes
     */
    public function __construct(
        public string $id,
        public string $workspaceName,
        public string $query,
        public string $replacement,
        public array $changes,
    ) {
    }

    /**
     * @param list<Outcome> $outcomes
     * @return self|null NULL if nothing was replaced
     */
    public static function fromOutcomes(WorkspaceName $workspaceName, SearchTerm $term, array $outcomes): ?self
    {
        $changes = array_values(array_filter(array_map(static fn (Outcome $outcome) => $outcome->change, $outcomes)));
        return $changes === []
            ? null
            : new self(bin2hex(random_bytes(8)), $workspaceName->value, $term->query, $term->replacement, $changes);
    }

    /**
     * @return int of replaced matches
     */
    public function count(): int
    {
        return array_sum(array_map(static fn (Change $change) => $change->count, $this->changes));
    }
}
