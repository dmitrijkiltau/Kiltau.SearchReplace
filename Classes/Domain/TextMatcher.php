<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Finds and replaces in plain text and in HTML. Only visible text is matched, never tags or attributes. Everything
 * outside a replaced match keeps its exact bytes.
 */
#[Flow\Proxy(false)]
final class TextMatcher
{
    /** characters of context shown on each side of a match */
    private const int CONTEXT = 60;

    /** a comment, a tag, a character reference, or a single character */
    private const string HTML_TOKEN = '/<!--.*?-->|<\/?[a-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>'
        . '|&(?:\#[0-9]+|\#x[0-9a-f]+|[a-z][a-z0-9]*);|./isu';

    /** tags that separate text, so nothing matches across them */
    private const string BLOCK_TAG = '/^<\/?(?:address|article|aside|blockquote|br|caption|dd|div|dl|dt|figcaption|figure'
        . '|footer|h[1-6]|header|hr|li|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul)(?![a-z0-9-])/i';

    /**
     * @return list<Occurrence>
     */
    public static function find(string $value, bool $isHtml, SearchTerm $term): array
    {
        if ($term->isEmpty()) {
            return [];
        }
        ['visible' => $visible, 'starts' => $starts, 'ends' => $ends, 'tags' => $tags] = self::read($value, $isHtml);
        // fails for invalid UTF-8, which is left alone
        if (!preg_match_all($term->pattern(), $visible, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $occurrences = [];
        foreach ($matches[0] as $index => [$text, $offset]) {
            // a match that begins or ends within a character reference has no position of its own
            $start = $starts[$offset] ?? null;
            $end = $ends[$offset + strlen($text)] ?? null;
            $crossesFormatting = $start === null || $end === null
                || array_filter($tags, static fn (int $tag) => $tag >= $start && $tag < $end) !== [];
            $occurrences[] = new Occurrence(
                $index,
                $start ?? 0,
                $end ?? 0,
                self::contextBefore(substr($visible, 0, $offset)),
                $text,
                self::contextAfter(substr($visible, $offset + strlen($text))),
                $crossesFormatting,
            );
        }
        return $occurrences;
    }

    /**
     * @param list<int> $indexes of the occurrences to replace, those that cross formatting are skipped
     */
    public static function replace(string $value, bool $isHtml, SearchTerm $term, array $indexes): string
    {
        $replacement = $isHtml ? self::escape($term->replacement) : $term->replacement;
        // from the end, so the positions in front stay valid
        foreach (array_reverse(self::find($value, $isHtml, $term)) as $occurrence) {
            if (!$occurrence->crossesFormatting && in_array($occurrence->index, $indexes, true)) {
                $value = substr_replace($value, $replacement, $occurrence->start, $occurrence->end - $occurrence->start);
            }
        }
        return $value;
    }

    /**
     * The visible text, and where each of its characters is in the value
     *
     * @return array{visible: string, starts: array<int,int>, ends: array<int,int>, tags: list<int>}
     */
    private static function read(string $value, bool $isHtml): array
    {
        $visible = '';
        $starts = $ends = $tags = [];
        preg_match_all($isHtml ? self::HTML_TOKEN : '/./su', $value, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$token, $offset]) {
            $length = strlen($token);
            $text = $token;
            if ($isHtml && $length > 1 && $token[0] === '<') {
                $tags[] = $offset;
                if (preg_match(self::BLOCK_TAG, $token)) {
                    $visible .= "\n";
                }
                continue;
            }
            if ($isHtml && $length > 1 && $token[0] === '&') {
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
