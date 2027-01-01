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
    /** not a character anyone searches for, so an expression needs no escaping */
    private const string DELIMITER = "\x01";

    /**
     * @param bool $isRegex the query is a regular expression, the replacement can use its groups as $1 or ${name}
     * @param bool $linkTargets addresses of links are searched too
     */
    public function __construct(
        public string $query,
        public string $replacement = '',
        public bool $matchCase = false,
        public bool $wholeWords = false,
        public bool $isRegex = false,
        public bool $linkTargets = false,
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
        $pattern = $this->expression();
        if ($this->wholeWords) {
            $pattern = '(?<![\p{L}\p{M}\p{N}_])(?:' . $pattern . ')(?![\p{L}\p{M}\p{N}_])';
        }
        // in an expression, ^ and $ stand for the ends of each line or block
        return self::DELIMITER . $pattern . self::DELIMITER . 'u' . ($this->isRegex ? 'm' : '') . ($this->matchCase ? '' : 'i');
    }

    /**
     * @return string|null why the regular expression cannot be used, NULL if it can
     */
    public function error(): ?string
    {
        if (!$this->isRegex || $this->isEmpty()) {
            return null;
        }
        $message = null;
        set_error_handler(static function (int $severity, string $warning) use (&$message): bool {
            $message = preg_replace('/^preg_match\(\): (?:Compilation failed: )?/', '', $warning);
            return true;
        });
        try {
            // alone first, so that it cannot close the group around it, and the position in the message is right
            foreach ([self::DELIMITER . $this->expression() . self::DELIMITER . 'u', $this->pattern()] as $pattern) {
                if (preg_match($pattern, '') === false) {
                    return $message ?? preg_last_error_msg();
                }
            }
        } finally {
            restore_error_handler();
        }
        return null;
    }

    private function expression(): string
    {
        $query = str_replace(["\u{00A0}", self::DELIMITER], [' ', ''], $this->query);
        return $this->isRegex ? $query : preg_quote($query);
    }
}
