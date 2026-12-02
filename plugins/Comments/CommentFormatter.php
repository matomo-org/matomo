<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Intl\Data\Provider\DateTimeFormatProvider;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Content\ContentParser;

/**
 * Turns stored comments into what the browser shows. Uses only data read beforehand, so formatting a page of comments
 * makes no query.
 *
 * The text is sent as parts (text, link, mention), never as HTML: the browser renders them as text nodes.
 */
class CommentFormatter
{
    private ContentParser $parser;

    private string $login;

    private string $siteTimezone;

    private ?string $dateTimePattern = null;

    private bool $isSuperUser;

    /**
     * @var array<string, ?string> login => registration time of the users that exist
     */
    private array $registrations;

    /**
     * @var array<string, mixed>
     */
    private array $mentionable;

    /**
     * @param array<string, ?string> $registrations login => registration time of the users that exist, see
     *                                              {@see SiteUsers::registrations()}
     * @param array<string, mixed> $mentionable the users with access to the website, by login
     * @param string $siteTimezone dates are shown in the website's timezone
     */
    public function __construct(ContentParser $parser, string $login, bool $isSuperUser, array $registrations, array $mentionable, string $siteTimezone = 'UTC')
    {
        $this->parser = $parser;
        $this->siteTimezone = $siteTimezone;
        $this->login = $login;
        $this->isSuperUser = $isSuperUser;
        $this->registrations = $registrations;
        $this->mentionable = $mentionable;
    }

    /**
     * @param array<string, mixed> $row a stored comment
     * @param array<string, array{count: int, users: string[], reacted: bool}> $reactions its reactions by emoji, see
     *                                                                              {@see ReactionDao::getSummaries()}
     * @return array<string, mixed>
     */
    public function format(array $row, array $reactions): array
    {
        $isDeleted = !empty($row['deleted_at']);
        $author = (string) $row['login'];
        $createdAt = (string) $row['created_at'];
        // the account that has the login now wrote it (not a deleted user whose login was created again)
        $authorExists = SiteUsers::isSameAccount($this->registrations, $author, $createdAt);
        $isOwn = $authorExists && $author === $this->login;

        $comment = [
            'id' => (int) $row['idcomment'],
            'parentId' => empty($row['parent_id']) ? null : (int) $row['parent_id'],
            'author' => $this->author($author, $authorExists),
            'isOwn' => $isOwn,
            'isDeleted' => $isDeleted,
            'canEdit' => !$isDeleted && $isOwn,
            'canDelete' => !$isDeleted && ($isOwn || $this->isSuperUser),
            'canReact' => !$isDeleted,
            'canReply' => !$isDeleted,
            'createdAt' => CommentService::toIso((string) $row['created_at']),
            'createdAtLabel' => $this->siteDateTime((string) $row['created_at']),
            'updatedAt' => $isDeleted ? null : CommentService::toIso($row['updated_at'] ?? null),
            'updatedAtLabel' => $isDeleted || empty($row['updated_at']) ? null : $this->siteDateTime((string) $row['updated_at']),
            'contentParts' => [],
            'text' => null,
            'embeds' => [],
            'reactions' => [],
        ];

        if ($isDeleted) {
            // nothing of a deleted comment is sent to the browser
            return $comment;
        }

        $content = (string) $row['content'];
        $comment['contentParts'] = $this->parser->render($content, function (string $login) use ($createdAt): bool {
            // a mention of a deleted user whose login was created again later is plain text
            return isset($this->mentionable[$login])
                && ($this->mentionable[$login]['registered'] === null || $this->mentionable[$login]['registered'] <= $createdAt);
        });
        if ($isOwn) {
            // what the author edits: mentions as they type them
            $comment['text'] = $this->parser->toPlainText($content);
        }

        $embeds = json_decode((string) ($row['embeds'] ?? ''), true);
        if (is_array($embeds)) {
            foreach (array_values($embeds) as $index => $embed) {
                if (is_array($embed)) {
                    // the parameters stay on the server: the data comes from getEmbed(), checked for the viewer
                    $comment['embeds'][] = ['index' => $index, 'type' => (string) ($embed['type'] ?? '')];
                }
            }
        }

        $comment['reactions'] = $this->reactions($reactions);

        return $comment;
    }

    /**
     * @return array{login: string, name: string, initials: string, isDeleted: bool}
     */
    private function author(string $login, bool $exists): array
    {
        if (!$exists) {
            return [
                'login' => '',
                'name' => Piwik::translate('Comments_DeletedUser'),
                'initials' => '?',
                'isDeleted' => true,
            ];
        }

        return [
            'login' => $login,
            // Matomo users have no display name: the login is the name
            'name' => $login,
            'initials' => self::initials($login),
            'isDeleted' => false,
        ];
    }

    /**
     * In the order of {@see Reactions::EMOJI}: count, whether the current user reacted, and up to
     * {@see Dao\ReactionDao::ROSTER_SIZE} names with the number of others.
     *
     * @param array<string, array{count: int, users: string[], reacted: bool}> $summaries
     * @return array<int, array<string, mixed>>
     */
    private function reactions(array $summaries): array
    {
        $reactions = [];
        foreach (Reactions::EMOJI as $code => $emoji) {
            if (empty($summaries[$code]['count'])) {
                continue;
            }
            $summary = $summaries[$code];
            $reactions[] = [
                'code' => $code,
                'emoji' => $emoji,
                'count' => $summary['count'],
                'reacted' => $summary['reacted'],
                'users' => $summary['users'],
                'others' => max(0, $summary['count'] - count($summary['users'])),
            ];
        }

        return $reactions;
    }

    /**
     * A stored UTC datetime as the date and time in the website's timezone, e.g. "May 6, 2026 11:30" (in the user's
     * language and 12/24-hour preference).
     */
    private function siteDateTime(string $datetime): string
    {
        if ($this->dateTimePattern === null) {
            $this->dateTimePattern = self::shortDateTimePattern();
        }

        return self::formatSiteDateTime($datetime, $this->siteTimezone, $this->dateTimePattern);
    }

    /**
     * The pattern of a short date and time without seconds (minutes are enough for a comment), in the current
     * language and the current user's 12/24-hour preference.
     */
    public static function shortDateTimePattern(): string
    {
        $pattern = StaticContainer::get(DateTimeFormatProvider::class)->getFormatPattern(Date::DATETIME_FORMAT_SHORT);

        return (string) preg_replace('/:ss/', '', $pattern);
    }

    /**
     * A stored UTC datetime in a website's timezone, formatted with the pattern.
     */
    public static function formatSiteDateTime(string $datetime, string $timezone, string $pattern): string
    {
        try {
            $local = Date::adjustForTimezone(Date::factory($datetime)->getTimestamp(), $timezone);
        } catch (\Exception $e) {
            $local = Date::factory($datetime)->getTimestamp();
        }

        return Date::factory($local)->getLocalized($pattern);
    }

    /**
     * Up to two letters for the avatar: the first letters of the first two words of the login ("john.doe" → "JD").
     */
    public static function initials(string $login): string
    {
        $local = explode('@', $login)[0] ?: $login;
        $words = preg_split('/[^\p{L}\p{N}]+/u', $local, -1, PREG_SPLIT_NO_EMPTY) ?: [$local];
        $initials = mb_substr($words[0], 0, 1, 'UTF-8');
        if (isset($words[1])) {
            $initials .= mb_substr($words[1], 0, 1, 'UTF-8');
        }

        return mb_strtoupper($initials, 'UTF-8');
    }
}
