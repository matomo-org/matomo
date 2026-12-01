<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Common;
use Piwik\Db;

/**
 * The users of a website as the comments see them: who can be mentioned and emailed (at least view access, super users
 * included, never the anonymous user nor an invited user who has not accepted yet), and who still exists.
 *
 * Every lookup is one query, whatever the number of users.
 */
class SiteUsers
{
    private const ROLES = ['view', 'write', 'admin'];

    /**
     * @var array<int, array<string, array{login: string, email: string}>>
     */
    private array $withAccess = [];

    /**
     * The users with at least view access to the website, by login, with their email (never sent to the browser).
     *
     * @return array<string, array{login: string, email: string}>
     */
    public function withAccess(int $idSite): array
    {
        if (!isset($this->withAccess[$idSite])) {
            $rows = Db::fetchAll(
                'SELECT u.login, u.email FROM ' . Common::prefixTable('user') . ' u
                  WHERE u.login <> ? AND u.invite_token IS NULL
                    AND (u.superuser_access = 1 OR EXISTS (
                        SELECT 1 FROM ' . Common::prefixTable('access') . ' a
                         WHERE a.login = u.login AND a.idsite = ? AND a.access IN (' . Common::getSqlStringFieldsArray(self::ROLES) . ')
                    ))
                  ORDER BY u.login ASC',
                array_merge(['anonymous', $idSite], self::ROLES)
            );

            $users = [];
            foreach ($rows as $row) {
                $users[(string) $row['login']] = ['login' => (string) $row['login'], 'email' => (string) $row['email']];
            }
            $this->withAccess[$idSite] = $users;
        }

        return $this->withAccess[$idSite];
    }

    public function hasAccess(int $idSite, string $login): bool
    {
        return $login !== '' && isset($this->withAccess($idSite)[$login]);
    }

    /**
     * The login a typed mention refers to: logins are compared ignoring case, as the database does.
     */
    public function resolveMention(int $idSite, string $typed): ?string
    {
        $users = $this->withAccess($idSite);
        if (isset($users[$typed])) {
            return $users[$typed]['login'];
        }
        $lower = mb_strtolower($typed, 'UTF-8');
        foreach ($users as $user) {
            // (array keys of numeric logins are integers: use the login of the row)
            if (mb_strtolower($user['login'], 'UTF-8') === $lower) {
                return $user['login'];
            }
        }

        return null;
    }

    /**
     * Which of the logins still exist (deleted users are shown as "Deleted user").
     *
     * @param string[] $logins
     * @return array<string, true>
     */
    public function existing(array $logins): array
    {
        $logins = array_values(array_unique(array_filter($logins, static fn ($login) => $login !== '')));
        if (empty($logins)) {
            return [];
        }

        $rows = Db::fetchAll(
            'SELECT login FROM ' . Common::prefixTable('user') . ' WHERE login IN (' . Common::getSqlStringFieldsArray($logins) . ')',
            $logins
        );

        return array_fill_keys(array_map('strval', array_column($rows, 'login')), true);
    }

    /**
     * Forgets what was read (after access changes, and in tests).
     */
    public function reset(): void
    {
        $this->withAccess = [];
    }
}
