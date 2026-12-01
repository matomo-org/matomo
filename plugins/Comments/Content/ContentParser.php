<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Content;

/**
 * Converts between what a user types, the stored form of a comment and the parts the UI and emails render.
 *
 * A comment is plain text. In its stored form a mention is the token `@[login]` and every literal backslash and every
 * literal `@[` the user typed is escaped with a backslash, so typed text can never turn into a token:
 *
 * - `\x` is the literal character x (used for `\\`, `\[` and, inside a token, `\]`);
 * - `@[login]` is a mention of `login`;
 * - anything else is literal text.
 */
class ContentParser
{
    /**
     * A mention as typed: `@` that does not continue a word or an email address, followed by the characters Matomo
     * allows in logins.
     */
    private const MENTION_PATTERN = '/(?<![\p{L}\p{N}_.@+\-])@([\p{L}\p{N}_.@+\-]+)/u';

    /**
     * Characters a typed mention may end with that are usually punctuation, not part of the login ("ask @root.").
     */
    private const TRAILING_PUNCTUATION = '.@+-';

    /**
     * Links: http and https URLs only.
     */
    private const URL_PATTERN = '~https?://[^\s<>"\'`\x{00A0}\x{2000}-\x{200B}\x{3000}]+~iu';

    /**
     * Characters a URL usually does not end with in running text ("see https://matomo.org.").
     */
    private const URL_TRAILING_PUNCTUATION = '.,;:!?\'"*_';

    public const PART_TEXT = 'text';
    public const PART_MENTION = 'mention';
    public const PART_LINK = 'link';

    /**
     * Normalises what a user typed: line breaks become `\n`, invisible control characters are removed and the text is
     * trimmed.
     */
    public function normalise(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // control characters other than line breaks and tabs never display; NUL and friends would only cause trouble
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        return trim($text);
    }

    /**
     * The number of characters of typed text, as a user counts them (code points, so an emoji counts once).
     */
    public function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * Converts typed text into the stored form. A typed `@name` becomes a mention when `$resolveLogin` knows it;
     * anything else stays literal text.
     *
     * @param callable(string): ?string $resolveLogin Returns the login a typed name refers to (the canonical spelling),
     *                                                or null when it is not a mentionable user.
     */
    public function encode(string $text, callable $resolveLogin): string
    {
        $stored = '';
        $offset = 0;
        preg_match_all(self::MENTION_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        // an @ inside a link (https://example.org/@name) is part of the link, never a mention
        preg_match_all(self::URL_PATTERN, $text, $urls, PREG_OFFSET_CAPTURE);
        $urlSpans = array_map(static fn ($url) => [$url[1], $url[1] + strlen($url[0])], $urls[0]);

        foreach ($matches as $match) {
            [$whole, $start] = $match[0];
            $candidate = $match[1][0];
            foreach ($urlSpans as [$urlStart, $urlEnd]) {
                if ($start >= $urlStart && $start < $urlEnd) {
                    continue 2;
                }
            }

            $stored .= $this->escapeText(substr($text, $offset, $start - $offset));
            $offset = $start + strlen($whole);

            [$login, $rest] = $this->resolveCandidate($candidate, $resolveLogin);
            if ($login === null) {
                $stored .= $this->escapeText($whole);
                continue;
            }

            $stored .= $this->mentionToken($login) . $this->escapeText($rest);
        }

        return $stored . $this->escapeText(substr($text, $offset));
    }

    /**
     * The token a mention is stored as.
     */
    public function mentionToken(string $login): string
    {
        return '@[' . str_replace(['\\', ']'], ['\\\\', '\\]'], $login) . ']';
    }

    /**
     * Splits stored content into text and mention parts, in order. Adjacent text is merged.
     *
     * @return list<array{type: string, text?: string, login?: string}>
     */
    public function parse(string $stored): array
    {
        $parts = [];
        $text = '';
        $length = strlen($stored);
        $i = 0;

        while ($i < $length) {
            $char = $stored[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $text .= $stored[$i + 1];
                $i += 2;
                continue;
            }

            if ($char === '@' && $i + 1 < $length && $stored[$i + 1] === '[') {
                $token = $this->readToken($stored, $i + 2);
                if ($token !== null) {
                    [$login, $next] = $token;
                    if ($text !== '') {
                        $parts[] = ['type' => self::PART_TEXT, 'text' => $text];
                        $text = '';
                    }
                    $parts[] = ['type' => self::PART_MENTION, 'login' => $login];
                    $i = $next;
                    continue;
                }
            }

            $text .= $char;
            $i++;
        }

        if ($text !== '') {
            $parts[] = ['type' => self::PART_TEXT, 'text' => $text];
        }

        return $parts;
    }

    /**
     * The logins mentioned in stored content, each once, in order of appearance.
     *
     * @return string[]
     */
    public function mentionedLogins(string $stored): array
    {
        $logins = [];
        foreach ($this->parse($stored) as $part) {
            if ($part['type'] === self::PART_MENTION) {
                $logins[$part['login']] = true;
            }
        }

        return array_map('strval', array_keys($logins));
    }

    /**
     * The parts to display: text with its links split out, and mentions. A mention of a login `$isMentionable` does
     * not accept (the user was deleted or has no access to the site) becomes the plain text `@login`.
     *
     * @param callable(string): bool $isMentionable
     * @return list<array{type: string, text: string, login?: string, url?: string}>
     */
    public function render(string $stored, callable $isMentionable): array
    {
        $parts = [];
        $text = '';
        foreach ($this->parse($stored) as $part) {
            if ($part['type'] === self::PART_MENTION && $isMentionable($part['login'])) {
                if ($text !== '') {
                    array_push($parts, ...$this->linkify($text));
                    $text = '';
                }
                $parts[] = ['type' => self::PART_MENTION, 'text' => '@' . $part['login'], 'login' => $part['login']];
                continue;
            }
            $text .= $part['type'] === self::PART_MENTION ? '@' . $part['login'] : $part['text'];
        }
        if ($text !== '') {
            array_push($parts, ...$this->linkify($text));
        }

        return $parts;
    }

    /**
     * The text a user would type to get this content: mentions are `@login`. Used to edit a comment.
     */
    public function toPlainText(string $stored): string
    {
        $text = '';
        foreach ($this->parse($stored) as $part) {
            $text .= $part['type'] === self::PART_MENTION ? '@' . $part['login'] : $part['text'];
        }

        return $text;
    }

    /**
     * Splits text into text and link parts. Only http and https URLs become links; trailing punctuation and an
     * unbalanced closing bracket stay outside the link.
     *
     * @return list<array{type: string, text: string, url?: string}>
     */
    public function linkify(string $text): array
    {
        $parts = [];
        $offset = 0;
        preg_match_all(self::URL_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [$url, $start]) {
            $url = $this->trimUrl($url);
            if (!preg_match('~^https?://[^/?#\s]~i', $url) || filter_var($this->asciiForValidation($url), FILTER_VALIDATE_URL) === false) {
                continue;
            }
            if ($start > $offset) {
                $parts[] = ['type' => self::PART_TEXT, 'text' => substr($text, $offset, $start - $offset)];
            }
            $parts[] = ['type' => self::PART_LINK, 'text' => $url, 'url' => $url];
            $offset = $start + strlen($url);
        }

        if ($offset < strlen($text)) {
            $parts[] = ['type' => self::PART_TEXT, 'text' => substr($text, $offset)];
        }

        return $parts;
    }

    /**
     * The first characters of a comment for emails, with mentions as `@name`, cut at a word boundary.
     *
     * @param callable(string): string $displayName The name to show for a login.
     */
    public function excerpt(string $stored, callable $displayName, int $maxLength = 500): string
    {
        $text = '';
        foreach ($this->parse($stored) as $part) {
            $text .= $part['type'] === self::PART_MENTION ? '@' . $displayName($part['login']) : $part['text'];
        }

        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        $cut = mb_substr($text, 0, $maxLength, 'UTF-8');
        $lastSpace = max(mb_strrpos($cut, ' ', 0, 'UTF-8') ?: 0, mb_strrpos($cut, "\n", 0, 'UTF-8') ?: 0);
        if ($lastSpace > $maxLength * 0.8) {
            $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
        }

        return rtrim($cut) . '…';
    }

    private function escapeText(string $text): string
    {
        return str_replace(['\\', '@['], ['\\\\', '@\\['], $text);
    }

    /**
     * @param callable(string): ?string $resolveLogin
     * @return array{0: ?string, 1: string} the login and the characters after it that are not part of it
     */
    private function resolveCandidate(string $candidate, callable $resolveLogin): array
    {
        $rest = '';
        while ($candidate !== '') {
            $login = $resolveLogin($candidate);
            if ($login !== null) {
                return [$login, $rest];
            }
            $last = substr($candidate, -1);
            if (strpos(self::TRAILING_PUNCTUATION, $last) === false) {
                break;
            }
            $rest = $last . $rest;
            $candidate = substr($candidate, 0, -1);
        }

        return [null, ''];
    }

    /**
     * @return array{0: string, 1: int}|null the login and the position after the token, or null when there is no
     *                                      closing bracket (then the characters are literal text)
     */
    private function readToken(string $stored, int $start): ?array
    {
        $login = '';
        $length = strlen($stored);
        for ($i = $start; $i < $length; $i++) {
            $char = $stored[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $login .= $stored[++$i];
                continue;
            }
            if ($char === ']') {
                return $login === '' ? null : [$login, $i + 1];
            }
            $login .= $char;
        }

        return null;
    }

    private function trimUrl(string $url): string
    {
        while ($url !== '') {
            $last = substr($url, -1);
            if (strpos(self::URL_TRAILING_PUNCTUATION, $last) !== false) {
                $url = substr($url, 0, -1);
                continue;
            }
            $pairs = [')' => '(', ']' => '[', '}' => '{'];
            if (isset($pairs[$last]) && substr_count($url, $last) > substr_count($url, $pairs[$last])) {
                $url = substr($url, 0, -1);
                continue;
            }
            break;
        }

        return $url;
    }

    /**
     * filter_var() only accepts ASCII: international characters (in an internationalised domain or path) are
     * replaced by a letter for the check only.
     */
    private function asciiForValidation(string $url): string
    {
        return (string) preg_replace('/[^\x20-\x7E]+/', 'x', $url);
    }
}
