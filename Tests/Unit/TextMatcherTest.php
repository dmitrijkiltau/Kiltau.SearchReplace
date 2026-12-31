<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Unit;

use Kiltau\SearchReplace\Domain\Occurrence;
use Kiltau\SearchReplace\Domain\SearchTerm;
use Kiltau\SearchReplace\Domain\TextMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextMatcherTest extends TestCase
{
    /**
     * @return iterable<string,array{string,bool,SearchTerm,string}> value, whether it is HTML, term, expected value
     */
    public static function replacements(): iterable
    {
        yield 'plain text' => ['Acme and Acme', false, new SearchTerm('Acme', 'Ecma'), 'Ecma and Ecma'];
        yield 'deletes with an empty replacement' => ['a big house', false, new SearchTerm('big '), 'a house'];
        yield 'plain text is not escaped' => ['a & b', false, new SearchTerm('&', '<and>'), 'a <and> b'];
        yield 'plain text with what looks like a tag' => ['<b>', false, new SearchTerm('b', 'i'), '<i>'];
        yield 'tag names are not matched' => ['<p>p</p>', true, new SearchTerm('p', 'q'), '<p>q</p>'];
        yield 'attributes are not matched' => [
            '<a href="https://acme.example/" title="Acme > all">Acme</a>', true, new SearchTerm('acme', 'Ecma'),
            '<a href="https://acme.example/" title="Acme > all">Ecma</a>',
        ];
        yield 'comments are not matched' => ['<!-- Acme -->Acme', true, new SearchTerm('Acme', 'Ecma'), '<!-- Acme -->Ecma'];
        yield 'entities are decoded' => ['Tom &amp; Jerry', true, new SearchTerm('Tom & Jerry', 'Tom & Co'), 'Tom &amp; Co'];
        yield 'numeric entities are decoded' => ['caf&#233; caf&#xe9;', true, new SearchTerm('café', 'tea'), 'tea tea'];
        yield 'entity names are not matched' => ['A &amp; amp', true, new SearchTerm('amp', 'x'), 'A &amp; x'];
        yield 'unknown entities are text' => ['&foo; bar', true, new SearchTerm('foo', 'baz'), '&baz; bar'];
        yield 'other entities keep their bytes' => ['&copy;&nbsp;Acme&nbsp;&gt;', true, new SearchTerm('Acme', 'Ecma'), '&copy;&nbsp;Ecma&nbsp;&gt;'];
        yield 'the replacement is escaped' => ['Acme', true, new SearchTerm('Acme', '<b>"A" & B</b>'), '&lt;b&gt;"A" &amp; B&lt;/b&gt;'];
        yield 'non-breaking space entity matches a space' => ['Acme&nbsp;Ltd', true, new SearchTerm('Acme Ltd', 'Ecma Ltd'), 'Ecma Ltd'];
        yield 'non-breaking space character matches a space' => ["Acme\u{00A0}Ltd", false, new SearchTerm('Acme Ltd', 'Ecma'), 'Ecma'];
        yield 'a non-breaking space in the query matches a space' => ['Acme Ltd', false, new SearchTerm("Acme\u{00A0}Ltd", 'Ecma'), 'Ecma'];
        yield 'a non-breaking space in the replacement' => ['ab', true, new SearchTerm('ab', "a\u{00A0}b"), 'a&nbsp;b'];
        yield 'umlauts ignore case' => ['Über ÜBER über', false, new SearchTerm('über', 'unter'), 'unter unter unter'];
        yield 'umlauts match case' => ['Über ÜBER über', false, new SearchTerm('über', 'unter', matchCase: true), 'Über ÜBER unter'];
        yield 'whole words' => ['Art, Artist, start. art', false, new SearchTerm('art', 'x', wholeWords: true), 'x, Artist, start. x'];
        yield 'whole words next to umlauts' => ['Bär Bärbel', false, new SearchTerm('Bär', 'x', wholeWords: true), 'x Bärbel'];
        yield 'whole words across formatting' => ['foo<b>bar</b>', true, new SearchTerm('bar', 'x', wholeWords: true), 'foo<b>bar</b>'];
        yield 'special characters are literal' => ['1.5 (a) 125', false, new SearchTerm('1.5 (a)', 'x'), 'x 125'];
        yield 'matches within formatting' => ['<strong>Acme</strong> <em>Acme</em>', true, new SearchTerm('Acme', 'Ecma'), '<strong>Ecma</strong> <em>Ecma</em>'];
        yield 'no match across paragraphs' => ['<p>Ac</p><p>me</p>', true, new SearchTerm('Acme', 'x'), '<p>Ac</p><p>me</p>'];
        yield 'no match across line breaks' => ['Ac<br>me', true, new SearchTerm('Acme', 'x'), 'Ac<br>me'];
        yield 'matches across formatting are left alone' => ['<b>Ac</b>me Acme', true, new SearchTerm('Acme', 'x'), '<b>Ac</b>me x'];
        yield 'invalid UTF-8 is left alone' => ["Acme \xff", false, new SearchTerm('Acme', 'x'), "Acme \xff"];
    }

    #[DataProvider('replacements')]
    public function testReplace(string $value, bool $isHtml, SearchTerm $term, string $expected): void
    {
        $indexes = array_keys(TextMatcher::find($value, $isHtml, $term));

        self::assertSame($expected, TextMatcher::replace($value, $isHtml, $term, $indexes));
    }

    public function testReplacesOnlyTheChosenOccurrences(): void
    {
        $term = new SearchTerm('a', 'xx');

        self::assertSame('a-xx-a-xx', TextMatcher::replace('a-a-a-a', false, $term, [1, 3]));
    }

    public function testMarksOccurrencesAcrossFormatting(): void
    {
        $occurrences = TextMatcher::find('<p>Acme, Ac<em>me</em> and <em>Acme</em></p>', true, new SearchTerm('Acme'));

        self::assertSame([false, true, false], array_map(static fn (Occurrence $o) => $o->crossesFormatting, $occurrences));
    }

    public function testShowsTheVisibleTextAroundAMatch(): void
    {
        [$occurrence] = TextMatcher::find('<p>One &amp; <b>two</b></p><p>three</p>', true, new SearchTerm('TWO'));

        self::assertSame(['One & ', 'two', ' three'], [$occurrence->before, $occurrence->text, $occurrence->after]);
    }

    public function testShortensLongContext(): void
    {
        [$occurrence] = TextMatcher::find(str_repeat('ä', 100) . 'x' . str_repeat('ö', 100), false, new SearchTerm('x'));

        self::assertSame('…' . str_repeat('ä', 60), $occurrence->before);
        self::assertSame(str_repeat('ö', 60) . '…', $occurrence->after);
    }

    public function testFindsNothingForAnEmptyQuery(): void
    {
        self::assertSame([], TextMatcher::find('Acme', false, new SearchTerm('')));
    }
}
