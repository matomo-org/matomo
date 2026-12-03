<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

/**
 * Who gets which email about a comment.
 *
 * - Every mentioned user who may receive emails gets the mention email, except the author.
 * - For a new comment, every watcher who may receive emails gets the new-comment email, except the author and the
 *   users who already get the mention email for this comment.
 * - Without a new comment (the mention emails sent after the response), watchers are not included.
 */
class RecipientCalculator
{
    /**
     * @param string $author The comment's author.
     * @param string[] $mentioned The users the comment mentions.
     * @param string[] $watchers The users watching the conversation.
     * @param callable(string): bool $canReceive Whether a user may get an email about this conversation now (exists,
     *                                           still has access).
     * @param bool $isNewComment False to compute the mention emails only: watchers are not notified.
     * @return array{mention: string[], comment: string[]}
     */
    public function compute(string $author, array $mentioned, array $watchers, callable $canReceive, bool $isNewComment): array
    {
        $mentionRecipients = [];
        foreach ($mentioned as $login) {
            $login = (string) $login;
            if ($login === '' || $login === $author || isset($mentionRecipients[$login]) || !$canReceive($login)) {
                continue;
            }
            $mentionRecipients[$login] = true;
        }

        $commentRecipients = [];
        if ($isNewComment) {
            foreach ($watchers as $login) {
                $login = (string) $login;
                if ($login === '' || $login === $author || isset($mentionRecipients[$login]) || isset($commentRecipients[$login]) || !$canReceive($login)) {
                    continue;
                }
                $commentRecipients[$login] = true;
            }
        }

        return [
            'mention' => array_map('strval', array_keys($mentionRecipients)),
            'comment' => array_map('strval', array_keys($commentRecipients)),
        ];
    }
}
