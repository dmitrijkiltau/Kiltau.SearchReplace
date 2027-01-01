<?php

declare(strict_types=1);

namespace Kiltau\SearchReplace\Tests\Unit;

use Kiltau\SearchReplace\Domain\InvalidExpression;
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

    /**
     * @return iterable<string,array{string,bool,SearchTerm,string}> value, whether it is HTML, term, expected value
     */
    public static function expressionReplacements(): iterable
    {
        $regex = static fn (string $query, string $replacement = '') => new SearchTerm($query, $replacement, isRegex: true);
        $links = static fn (string $query, string $replacement = '', bool $isRegex = false)
            => new SearchTerm($query, $replacement, isRegex: $isRegex, linkTargets: true);

        yield 'groups' => ['2026-12-31', false, $regex('(\d+)-(\d+)-(\d+)', '$3.$2.$1'), '31.12.2026'];
        yield 'the whole match, named groups and dollar signs' => [
            'ab', false, $regex('(?<first>a)b', '$0 ${first} ${1}1 $$1 $9.'), 'ab a a1 $1 .',
        ];
        yield 'dollar signs are literal without an expression' => ['a', false, new SearchTerm('a', '$0'), '$0'];
        yield 'a group keeps its bytes' => [
            '<p>1&nbsp;&amp;&#233;kg</p>', true, $regex('(1 &é)(kg)', '$2 <$1'), '<p>kg &lt;1&nbsp;&amp;&#233;</p>',
        ];
        yield 'slashes need no escaping' => ['a/b', false, $regex('a/b', 'x'), 'x'];
        yield 'empty matches are skipped' => ['baaab', false, $regex('a*', 'x'), 'bxb'];
        yield 'lines have ends of their own' => ["a\na", false, $regex('^a$', 'x'), "x\nx"];
        yield 'blocks have ends of their own' => ['<p>a b</p><p>a</p>', true, $regex('^a', 'x'), '<p>x b</p><p>x</p>'];
        yield 'nothing matches across blocks' => ['<p>a</p><p>b</p>', true, $regex('a\s+b', 'x'), '<p>a</p><p>b</p>'];
        yield 'whole words around alternatives' => [
            'cat cats dogs dog', false, new SearchTerm('cat|dog', 'x', wholeWords: true, isRegex: true), 'x cats dogs x',
        ];
        yield 'link targets are left alone unless asked for' => [
            '<a href="/old">old</a>', true, new SearchTerm('old', 'new'), '<a href="/old">new</a>',
        ];
        yield 'link targets' => [
            '<a title="href=old" data-href="old" href="https://old.example/?a=1&amp;b=2">old</a>', true,
            $links('old.example/?a=1&b', 'new.example/?a=1&b'),
            '<a title="href=old" data-href="old" href="https://new.example/?a=1&amp;b=2">old</a>',
        ];
        yield 'text and link targets of one value' => [
            "<p>old <a href='/old'>old</a></p>", true, $links('old', 'new'), "<p>new <a href='/new'>new</a></p>",
        ];
        yield 'a replacement cannot end a link target' => [
            '<a href="x">y</a>', true, $links('x', '" onclick="a'),
            '<a href="&quot;%20onclick=&quot;a">y</a>',
        ];
        yield 'links within comments are left alone' => [
            '<!-- <a href="old"> -->', true, $links('old', 'new'), '<!-- <a href="old"> -->',
        ];
        yield 'an expression anchored to a link target' => [
            '<a href="http://a.example">http://a.example</a>', true, $links('^http:(?=//a)', 'https:', true),
            '<a href="https://a.example">https://a.example</a>',
        ];
    }

    #[DataProvider('replacements')]
    #[DataProvider('expressionReplacements')]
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

    public function testSearchesAValueThatIsALinkOnlyWithLinkTargets(): void
    {
        $term = new SearchTerm('old', 'new', linkTargets: true);

        self::assertSame([], TextMatcher::find('/old&amp;', false, new SearchTerm('old'), true));
        self::assertSame('/new&amp;', TextMatcher::replace('/old&amp;', false, $term, [0], true));
    }

    public function testShowsTheLinkOfAMatchInItsTarget(): void
    {
        [$occurrence] = TextMatcher::find('<a href="/old">Read <b>more</b></a>', true, new SearchTerm('old', linkTargets: true));

        self::assertSame([true, 'Read more', '/', 'old'], [$occurrence->isLink, $occurrence->linkText, $occurrence->before, $occurrence->text]);
    }

    public function testTellsWhetherALinkWouldRunCode(): void
    {
        self::assertTrue(TextMatcher::addsUnsafeLink('<a href="/x">x</a>', '<a href=" JavaScript&colon;x()">x</a>', true));
        self::assertTrue(TextMatcher::addsUnsafeLink('node://1', "java\tscript:x()", false, true));
        self::assertFalse(TextMatcher::addsUnsafeLink('<a href="/x">x</a>', '<a href="/x">javascript:</a>', true));
        self::assertFalse(TextMatcher::addsUnsafeLink('javascript:a', 'javascript:b', false, true));
    }

    public function testExplainsAnExpressionThatCannotBeUsed(): void
    {
        self::assertStringContainsString('offset 1', (new SearchTerm('(', isRegex: true))->error() ?? '');
        self::assertNotNull((new SearchTerm('a)|(b', wholeWords: true, isRegex: true))->error());
        self::assertNull((new SearchTerm('('))->error());
        self::assertNull((new SearchTerm('a|b', isRegex: true))->error());
    }

    public function testStopsAnExpressionThatBacktracksTooMuch(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1000');
        $jit = ini_set('pcre.jit', '0');
        $this->expectException(InvalidExpression::class);
        try {
            TextMatcher::find(str_repeat('a', 50) . '!', false, new SearchTerm('(a+)+$', isRegex: true));
        } finally {
            ini_set('pcre.backtrack_limit', (string)$limit);
            ini_set('pcre.jit', (string)$jit);
        }
    }

    public function testFindsNothingForAnEmptyQuery(): void
    {
        self::assertSame([], TextMatcher::find('Acme', false, new SearchTerm('')));
    }
}
