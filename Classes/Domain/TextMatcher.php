<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Finds and replaces in plain text and in HTML. In HTML only visible text and, if asked for, the addresses of links are
 * matched, never tags or other attributes. Everything outside a replaced match keeps its exact bytes.
 */
#[Flow\Proxy(false)]
final class TextMatcher
{
    /** characters of context shown on each side of a match */
    private const int CONTEXT = 60;

    /** characters of the text of a link that are shown */
    private const int LINK_TEXT = 40;

    private const string COMMENT = '<!--.*?-->';

    private const string TAG = '<\/?[a-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>';

    private const string REFERENCE = '&(?:\#[0-9]+|\#x[0-9a-f]+|[a-z][a-z0-9]*);';

    private const string HTML_TOKEN = '/' . self::COMMENT . '|' . self::TAG . '|' . self::REFERENCE . '|./isu';

    private const string ATTRIBUTE_TOKEN = '/' . self::REFERENCE . '|./isu';

    private const string PLAIN_TOKEN = '/./su';

    /** one attribute of a tag, so that nothing within a value is taken for the next one */
    private const string ATTRIBUTE = '/\s+([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/';

    /** tags that separate text, so nothing matches across them */
    private const string BLOCK_TAG = '/^<\/?(?:address|article|aside|blockquote|br|caption|dd|div|dl|dt|figcaption|figure'
        . '|footer|h[1-6]|header|hr|li|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul)(?![a-z0-9-])/i';

    /** a group of the expression in the replacement, or a dollar sign */
    private const string GROUP = '/(\$\$|\$\d{1,2}|\$\{\w+\})/';

    private const string UNSAFE_SCHEME = '/^(?:javascript|vbscript|data):/i';

    /**
     * The matches in the text, then those in the addresses of links
     *
     * @param bool $isLink the value is the address of a link, and only searched as one
     * @return list<Occurrence>
     * @throws InvalidExpression
     */
    public static function find(string $value, bool $isHtml, SearchTerm $term, bool $isLink = false): array
    {
        if ($term->isEmpty() || ($isLink && !$term->linkTargets)) {
            return [];
        }
        $occurrences = [];
        if ($isLink) {
            self::findIn($occurrences, $value, self::read($value, 0, self::PLAIN_TOKEN), $term, null, true);
            return $occurrences;
        }
        $text = self::read($value, 0, $isHtml ? self::HTML_TOKEN : self::PLAIN_TOKEN);
        self::findIn($occurrences, $value, $text, $term, $isHtml ? self::escape(...) : null);
        if ($isHtml && $term->linkTargets) {
            foreach (self::links($value) as ['target' => $target, 'offset' => $offset, 'text' => $linkText]) {
                $segment = self::read($target, $offset, self::ATTRIBUTE_TOKEN);
                self::findIn($occurrences, $value, $segment, $term, self::escapeAttribute(...), true, $linkText);
            }
        }
        return $occurrences;
    }

    /**
     * @param list<int> $indexes of the occurrences to replace, those that cross formatting are skipped
     * @throws InvalidExpression
     */
    public static function replace(string $value, bool $isHtml, SearchTerm $term, array $indexes, bool $isLink = false): string
    {
        $chosen = array_filter(
            self::find($value, $isHtml, $term, $isLink),
            static fn (Occurrence $occurrence) => !$occurrence->crossesFormatting
                && in_array($occurrence->index, $indexes, true)
        );
        // from the end, so the positions in front stay valid
        usort($chosen, static fn (Occurrence $a, Occurrence $b) => $b->start <=> $a->start);
        foreach ($chosen as $occurrence) {
            $value = substr_replace($value, $occurrence->written, $occurrence->start, $occurrence->end - $occurrence->start);
        }
        return $value;
    }

    /**
     * Whether the new value has a link that runs code, which the old one did not have
     */
    public static function addsUnsafeLink(string $old, string $new, bool $isHtml, bool $isLink = false): bool
    {
        $count = static fn (string $value): int => count(array_filter(
            match (true) {
                $isLink => [$value],
                $isHtml => array_column(self::links($value), 'target'),
                default => [],
            },
            // browsers ignore white space and control characters within the scheme
            static fn (string $target) => preg_match(self::UNSAFE_SCHEME, preg_replace(
                '/[\x00-\x20]+/',
                '',
                html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            ) ?? '') === 1
        ));
        return $count($new) > $count($old);
    }

    /**
     * @param list<Occurrence> $occurrences that the matches are added to
     * @param array{visible: string, starts: array<int,int>, ends: array<int,int>, tags: list<int>} $segment
     * @param \Closure|null $escape turns text into what the value holds, NULL if that is the same
     */
    private static function findIn(
        array &$occurrences,
        string $value,
        array $segment,
        SearchTerm $term,
        ?\Closure $escape,
        bool $isLink = false,
        ?string $linkText = null,
    ): void {
        ['visible' => $visible, 'starts' => $starts, 'ends' => $ends, 'tags' => $tags] = $segment;
        $escape ??= static fn (string $text): string => $text;
        if (preg_match_all($term->pattern(), $visible, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            // invalid UTF-8 is left alone
            if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
                return;
            }
            throw new InvalidExpression(preg_last_error_msg(), 1798761600);
        }
        // where a part of the visible text is in the value, NULL if it has no position or is formatted differently
        $range = static function (int $offset, string $text) use ($starts, $ends, $tags): ?array {
            $start = $starts[$offset] ?? null;
            $end = $ends[$offset + strlen($text)] ?? null;
            // a part that begins or ends within a character reference has no position of its own
            return $start === null || $end === null
                || array_filter($tags, static fn (int $tag) => $tag >= $start && $tag < $end) !== []
                ? null
                : [$start, $end];
        };
        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            // such as ^ or x*, which match nothing
            if ($text === '') {
                continue;
            }
            $position = $range($offset, $text);
            [$replacement, $written] = self::expand($term, $match, $value, $range, $escape);
            $occurrences[] = new Occurrence(
                count($occurrences),
                $position[0] ?? 0,
                $position[1] ?? 0,
                self::contextBefore(substr($visible, 0, $offset)),
                $text,
                self::contextAfter(substr($visible, $offset + strlen($text))),
                $position === null,
                $replacement,
                $written,
                $isLink,
                $linkText,
            );
        }
    }

    /**
     * The replacement of one match, as it is visible and as it is written. A group keeps the bytes it has in the value.
     *
     * @param array<int|string,array{string,int}> $match
     * @param \Closure(int, string): (array{int,int}|null) $range
     * @param \Closure(string): string $escape
     * @return array{string,string}
     */
    private static function expand(SearchTerm $term, array $match, string $value, \Closure $range, \Closure $escape): array
    {
        if (!$term->isRegex) {
            return [$term->replacement, $escape($term->replacement)];
        }
        $shown = $written = '';
        foreach (preg_split(self::GROUP, $term->replacement, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            // the groups are at the odd places
            if ($index % 2 === 0 || $part === '$$') {
                $part = $part === '$$' ? '$' : $part;
                $shown .= $part;
                $written .= $escape($part);
                continue;
            }
            $name = trim($part, '${}');
            [$text, $offset] = $match[ctype_digit($name) ? (int)$name : $name] ?? ['', -1];
            if ($offset < 0 || $text === '') {
                continue;
            }
            $position = $range($offset, $text);
            $shown .= $text;
            $written .= $position === null ? $escape($text) : substr($value, $position[0], $position[1] - $position[0]);
        }
        return [$shown, $written];
    }

    /**
     * The addresses of the links in HTML, as they are written there
     *
     * @return list<array{target: string, offset: int, text: string}>
     */
    private static function links(string $html): array
    {
        $links = [];
        // comments are matched too, so that a link within one is passed over
        preg_match_all('/' . self::COMMENT . '|' . self::TAG . '/is', $html, $tags, PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $tagOffset]) {
            if (!preg_match('/^<(a|area)(?=\s)/i', $tag, $name)) {
                continue;
            }
            preg_match_all(self::ATTRIBUTE, $tag, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($attributes as $attribute) {
                if (strcasecmp($attribute[1][0], 'href') !== 0 || count($attribute) < 3) {
                    continue;
                }
                // the last group is the one of the quotes that are used
                [$target, $offset] = $attribute[count($attribute) - 1];
                $text = '';
                if (strtolower($name[1]) === 'a') {
                    $rest = substr($html, $tagOffset + strlen($tag));
                    $end = stripos($rest, '</a');
                    $text = trim(html_entity_decode(strip_tags($end === false ? $rest : substr($rest, 0, $end)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                $links[] = [
                    'target' => $target,
                    'offset' => $tagOffset + $offset,
                    'text' => mb_strlen($text) > self::LINK_TEXT ? mb_substr($text, 0, self::LINK_TEXT) . '…' : $text,
                ];
                break;
            }
        }
        return $links;
    }

    /**
     * The visible text, and where each of its characters is in the value
     *
     * @param string $part of the value, which begins at the given offset
     * @param string $pattern of one token, which also tells whether there are tags and character references
     * @return array{visible: string, starts: array<int,int>, ends: array<int,int>, tags: list<int>}
     */
    private static function read(string $part, int $base, string $pattern): array
    {
        $isHtml = $pattern === self::HTML_TOKEN;
        $hasReferences = $pattern !== self::PLAIN_TOKEN;
        $visible = '';
        $starts = $ends = $tags = [];
        preg_match_all($pattern, $part, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$token, $offset]) {
            $offset += $base;
            $length = strlen($token);
            $text = $token;
            if ($isHtml && $length > 1 && $token[0] === '<') {
                $tags[] = $offset;
                if (preg_match(self::BLOCK_TAG, $token)) {
                    $visible .= "\n";
                }
                continue;
            }
            if ($hasReferences && $length > 1 && $token[0] === '&') {
                $text = html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                // an unknown name is shown as it is written
                if ($text === $token) {
                    foreach (str_split($token) as $i => $character) {
                        $starts[strlen($visible)] = $offset + $i;
                        $visible .= $character;
                        $ends[strlen($visible)] = $offset + $i + 1;
                    }
                    continue;
                }
            }
            $starts[strlen($visible)] = $offset;
            $visible .= $text === "\u{00A0}" ? ' ' : $text;
            $ends[strlen($visible)] = $offset + $length;
        }
        return ['visible' => $visible, 'starts' => $starts, 'ends' => $ends, 'tags' => $tags];
    }

    /**
     * Cannot add markup, and keeps quotes as the editor writes them
     */
    private static function escape(string $text): string
    {
        return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * Cannot end the attribute, whichever quotes it has, or add one
     */
    private static function escapeAttribute(string $text): string
    {
        // an unquoted value ends at white space
        return strtr(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'), [
            ' ' => '%20', "\t" => '%09', "\n" => '%0A', "\r" => '%0D',
        ]);
    }

    private static function contextBefore(string $text): string
    {
        $text = self::oneLine($text);
        return mb_strlen($text) > self::CONTEXT ? '…' . mb_substr($text, -self::CONTEXT) : ltrim($text);
    }

    private static function contextAfter(string $text): string
    {
        $text = self::oneLine($text);
        return mb_strlen($text) > self::CONTEXT ? mb_substr($text, 0, self::CONTEXT) . '…' : rtrim($text);
    }

    private static function oneLine(string $text): string
    {
        // closing and opening tags of blocks follow each other
        return preg_replace('/\n+/', ' ', $text) ?? $text;
    }
}
