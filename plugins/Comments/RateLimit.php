<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Config;
use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Dao\CommentDao;

/**
 * How many comments and replies one user may post: a short (burst) and a daily limit, per user and across all
 * websites, set in the `[Comments]` section of the config (0 disables a limit). Edits and reactions are not limited.
 *
 * The comments in the window are counted before the new one is saved, deleted comments included (deleting and
 * posting again doesn't get around it). There is no lock: requests posted at the same moment may each see the count
 * below the limit, so a few more comments than the limit can get through under concurrency. That is acceptable for
 * a limit against floods and accidental loops; it costs one indexed count query per comment.
 */
class RateLimit
{
    public const BURST_COMMENTS = 'rate_limit_burst_comments';
    public const BURST_SECONDS = 'rate_limit_burst_seconds';
    public const DAILY_COMMENTS = 'rate_limit_daily_comments';
    public const DAILY_SECONDS = 'rate_limit_daily_seconds';

    private const DEFAULTS = [
        self::BURST_COMMENTS => 25,
        self::BURST_SECONDS => 300,
        self::DAILY_COMMENTS => 150,
        self::DAILY_SECONDS => 86400,
    ];

    private CommentDao $commentDao;

    public function __construct(CommentDao $commentDao)
    {
        $this->commentDao = $commentDao;
    }

    /**
     * Throws when the user may not post another comment now. The daily limit is checked first: its message tells the
     * user that waiting a few minutes won't help.
     *
     * @throws \InvalidArgumentException
     */
    public function check(string $login): void
    {
        if ($this->isReached($login, self::DAILY_COMMENTS, self::DAILY_SECONDS)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorDailyRateLimit'));
        }
        if ($this->isReached($login, self::BURST_COMMENTS, self::BURST_SECONDS)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorRateLimit'));
        }
    }

    private function isReached(string $login, string $countKey, string $secondsKey): bool
    {
        $limit = $this->setting($countKey);
        $seconds = $this->setting($secondsKey);
        if ($limit <= 0 || $seconds <= 0) {
            return false;
        }
        $since = Date::now()->subSeconds($seconds)->getDatetime();

        return $this->commentDao->countCreatedSince($login, $since) >= $limit;
    }

    private function setting(string $key): int
    {
        $section = Config::getInstance()->Comments;
        $value = is_array($section) && array_key_exists($key, $section) ? $section[$key] : self::DEFAULTS[$key];

        return is_numeric($value) ? (int) $value : self::DEFAULTS[$key];
    }
}
