<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Comments\Content\ContentParser;

/**
 * @group Comments
 * @group CommentsUnit
 */
class ContentParserTest extends TestCase
{
    private ContentParser $parser;

    /**
     * @var callable(string): ?string
     */
    private $resolve;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new ContentParser();
        $known = ['root' => 'root', 'jane.doe' => 'jane.doe', 'mike@example.com' => 'mike@example.com', 'anna' => 'Anna'];
        $this->resolve = static function (string $typed) use ($known): ?string {
            return $known[strtolower($typed)] ?? null;
        };
    }

    public function testNormaliseTrimsAndUnifiesLineBreaksAndDropsControlCharacters(): void
    {
        $this->assertSame("a\nb\nc\td", $this->parser->normalise("  a\r\nb\rc\td\x00\x07  "));
    }

    public function testLengthCountsCharactersNotBytes(): void
    {
        $this->assertSame(3, $this->parser->length('é👍ש'));
    }

    public function testEncodeTurnsKnownMentionsIntoTokens(): void
    {
        $this->assertSame('Hi @[root] and @[jane.doe]!', $this->parser->encode('Hi @root and @jane.doe!', $this->resolve));
    }

    public function testEncodeUsesTheCanonicalLogin(): void
    {
        $this->assertSame('@[Anna]', $this->parser->encode('@ANNA', $this->resolve));
    }

    public function testEncodeKeepsTrailingPunctuationOutsideTheMention(): void
    {
        $this->assertSame('ask @[root]. Or @[jane.doe]-', $this->parser->encode('ask @root. Or @jane.doe-', $this->resolve));
    }

    public function testEncodeDoesNotStripLettersToFindAShorterLogin(): void
    {
        $this->assertSame('@rootbeer', $this->parser->encode('@rootbeer', $this->resolve));
    }

    public function testEncodeHandlesLoginsWithAnAt(): void
    {
        $this->assertSame('@[mike@example.com] hi', $this->parser->encode('@mike@example.com hi', $this->resolve));
    }

    public function testAnAtInsideALinkIsNotAMention(): void
    {
        $stored = $this->parser->encode('see https://example.org/@root/profile and @root', $this->resolve);

        $this->assertSame(['root'], $this->parser->mentionedLogins($stored));
        $parts = $this->parser->render($stored, static fn (): bool => true);
        $this->assertSame(['type' => 'link', 'text' => 'https://example.org/@root/profile', 'url' => 'https://example.org/@root/profile'], $parts[1]);
        $this->assertSame('mention', $parts[3]['type']);
    }

    public function testEncodeLeavesUnknownMentionsAndEmailAddressesAsText(): void
    {
        $stored = $this->parser->encode('mail info@root.com or @nobody', $this->resolve);
        $this->assertSame('mail info@root.com or @nobody', $stored);
        $this->assertSame([], $this->parser->mentionedLogins($stored));
    }

    public function testTypedTokenLikeTextIsEscapedAndNeverBecomesAMention(): void
    {
        $typed = 'literal @[root] and \\@[root] and back\\slash';
        $stored = $this->parser->encode($typed, $this->resolve);

        $this->assertSame([], $this->parser->mentionedLogins($stored));
        $this->assertSame($typed, $this->parser->toPlainText($stored));
        $this->assertSame([['type' => 'text', 'text' => $typed]], $this->parser->parse($stored));
    }

    public function testEncodeThenParseRoundTrips(): void
    {
        $typed = "Hey @root,\nsee @[x] \\n and @jane.doe 👍 مرحبا";
        $stored = $this->parser->encode($typed, $this->resolve);

        $this->assertSame($typed, $this->parser->toPlainText($stored));
        $this->assertSame(['root', 'jane.doe'], $this->parser->mentionedLogins($stored));
    }

    public function testMentionTokenEscapesBracketsInLogins(): void
    {
        $token = $this->parser->mentionToken('we]ird\\login');
        $this->assertSame('@[we\\]ird\\\\login]', $token);
        $this->assertSame([['type' => 'mention', 'login' => 'we]ird\\login']], $this->parser->parse($token));
    }

    public function testUnclosedTokenIsText(): void
    {
        $this->assertSame([['type' => 'text', 'text' => '@[root']], $this->parser->parse('@[root'));
        $this->assertSame([['type' => 'text', 'text' => '@[]']], $this->parser->parse('@[]'));
    }

    public function testMentionedLoginsAreUniqueInOrder(): void
    {
        $this->assertSame(['jane.doe', 'root'], $this->parser->mentionedLogins('@[jane.doe] @[root] @[jane.doe]'));
    }

    public function testRenderShowsMentionsOfUsersWithAccessAsMentionsAndOthersAsText(): void
    {
        $parts = $this->parser->render('@[root] and @[gone]', static fn (string $login): bool => $login === 'root');

        $this->assertSame([
            ['type' => 'mention', 'text' => '@root', 'login' => 'root'],
            ['type' => 'text', 'text' => ' and @gone'],
        ], $parts);
    }

    public function testRenderLinksUrls(): void
    {
        $parts = $this->parser->render('See https://matomo.org/faq?a=1&b=2. Then (http://example.com/x_(y)) ok', static fn (): bool => true);

        $this->assertSame([
            ['type' => 'text', 'text' => 'See '],
            ['type' => 'link', 'text' => 'https://matomo.org/faq?a=1&b=2', 'url' => 'https://matomo.org/faq?a=1&b=2'],
            ['type' => 'text', 'text' => '. Then ('],
            ['type' => 'link', 'text' => 'http://example.com/x_(y)', 'url' => 'http://example.com/x_(y)'],
            ['type' => 'text', 'text' => ') ok'],
        ], $parts);
    }

    public function testLinkifyIgnoresOtherSchemesAndHtml(): void
    {
        $text = 'javascript:alert(1) <a href="https://evil.example">x</a> ftp://files.example data:text/html,<b>';
        $parts = $this->parser->linkify($text);

        // only the https URL inside the HTML becomes a link, cut before the quote; everything else stays text
        $links = array_values(array_filter($parts, static fn ($part) => $part['type'] === 'link'));
        $this->assertSame([['type' => 'link', 'text' => 'https://evil.example', 'url' => 'https://evil.example']], $links);
        $this->assertSame($text, implode('', array_column($parts, 'text')));
    }

    public function testLinkifyKeepsInternationalUrls(): void
    {
        $parts = $this->parser->linkify('https://例え.jp/パス');
        $this->assertSame('link', $parts[0]['type']);
    }

    public function testLinkifyIgnoresUrlsWithoutHost(): void
    {
        $this->assertSame([['type' => 'text', 'text' => 'https:// nothing']], $this->parser->linkify('https:// nothing'));
    }

    public function testHtmlIsNeverInterpreted(): void
    {
        $stored = $this->parser->encode('<script>alert(1)</script> @root', $this->resolve);
        $parts = $this->parser->render($stored, static fn (): bool => true);

        $this->assertSame('<script>alert(1)</script> ', $parts[0]['text']);
    }

    public function testExcerptUsesDisplayNamesAndCutsAtAWord(): void
    {
        $stored = '@[root] ' . str_repeat('word ', 200);
        $excerpt = $this->parser->excerpt($stored, static fn (string $login): string => strtoupper($login), 50);

        $this->assertStringStartsWith('@ROOT word', $excerpt);
        $this->assertStringEndsWith('word…', $excerpt);
        $this->assertLessThanOrEqual(51, mb_strlen($excerpt));
    }

    public function testExcerptOfAShortCommentIsTheWholeText(): void
    {
        $this->assertSame('short', $this->parser->excerpt('short', static fn (string $l): string => $l));
    }
}
