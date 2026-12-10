<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Updates;

use Piwik\Common;
use Piwik\Db;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates;
use Piwik\ViewDataTable\Manager as ViewDataTableManager;

/**
 * Moves the saved report view settings of each user to option names that start with a hash of the login.
 */
class Updates_6_2_0_b1 extends Updates
{
    private const PREVIOUS_OPTION_NAME_PREFIX = 'viewDataTableParameters_';
    private const NAMES_PER_QUERY = 500;
    private const MAX_OPTION_NAME_LENGTH = 191;

    private MigrationFactory $migration;

    public function __construct(MigrationFactory $factory)
    {
        $this->migration = $factory;
    }

    /**
     * @return Migration[]
     */
    public function getMigrations(Updater $updater)
    {
        $optionTable = Common::prefixTable('option');
        $previousNamesLike = str_replace('_', '\_', self::PREVIOUS_OPTION_NAME_PREFIX) . '%';

        $optionNames = array_column(
            Db::fetchAll("SELECT option_name FROM `$optionTable` WHERE option_name LIKE ?", [$previousNamesLike]),
            'option_name'
        );
        if (empty($optionNames)) {
            return [];
        }

        $migrations = [];
        foreach ($this->groupOptionNamesByLogin($optionNames) as $login => $namesOfLogin) {
            $previousPrefix = self::PREVIOUS_OPTION_NAME_PREFIX . $login . '_';
            $newPrefix = ViewDataTableManager::getUserOptionNamePrefix((string) $login);

            // a name that gets too long is cut like Option::set() does, which can only be done one name at a time
            $namesToCut = array_filter($namesOfLogin, function ($name) use ($previousPrefix, $newPrefix) {
                return strlen($newPrefix) + strlen($name) - strlen($previousPrefix) > self::MAX_OPTION_NAME_LENGTH;
            });
            foreach ($namesToCut as $name) {
                $newName = substr($newPrefix . substr($name, strlen($previousPrefix)), 0, self::MAX_OPTION_NAME_LENGTH);
                $migrations[] = $this->migration->db->boundSql(
                    "UPDATE IGNORE `$optionTable` SET option_name = ? WHERE option_name = ?",
                    [$newName, $name]
                );
            }

            $names = array_diff($namesOfLogin, $namesToCut);
            foreach (array_chunk($names, self::NAMES_PER_QUERY) as $chunk) {
                // IGNORE keeps a setting the user already saved under the new name, the old one is deleted below
                $sql = sprintf(
                    'UPDATE IGNORE `%s` SET option_name = CONCAT(?, SUBSTRING(option_name, ?)) WHERE option_name IN (%s)',
                    $optionTable,
                    Common::getSqlStringFieldsArray($chunk)
                );
                $bind = array_merge([$newPrefix, mb_strlen($previousPrefix) + 1], $chunk);
                $migrations[] = $this->migration->db->boundSql($sql, $bind);
            }
        }

        // settings that could not be matched to exactly one existing user
        $migrations[] = $this->migration->db->boundSql(
            "DELETE FROM `$optionTable` WHERE option_name LIKE ?",
            [$previousNamesLike]
        );

        return $migrations;
    }

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }

    /**
     * Returns the option names that can be matched to exactly one existing user, grouped by that user's login.
     *
     * @param string[] $optionNames
     * @return array<string, string[]>
     */
    private function groupOptionNamesByLogin(array $optionNames): array
    {
        $logins = array_flip(array_column(Db::fetchAll('SELECT login FROM `' . Common::prefixTable('user') . '`'), 'login'));
        $logins['anonymous'] = true;

        $namesByLogin = [];
        foreach ($optionNames as $optionName) {
            $remainder = substr($optionName, strlen(self::PREVIOUS_OPTION_NAME_PREFIX));

            $matchingLogins = [];
            $offset = 0;
            while (($position = strpos($remainder, '_', $offset)) !== false) {
                $candidate = substr($remainder, 0, $position);
                if (isset($logins[$candidate])) {
                    $matchingLogins[] = $candidate;
                }
                $offset = $position + 1;
            }

            if (count($matchingLogins) > 1) {
                // the name continues with the report, which starts with "<Module>.", so keep the logins followed by that
                $matchingLogins = array_values(array_filter(
                    $matchingLogins,
                    function ($login) use ($remainder) {
                        $report = substr($remainder, strlen((string) $login) + 1);
                        $dot = strpos($report, '.');

                        return $dot !== false && strpos(substr($report, 0, $dot), '_') === false;
                    }
                ));
            }

            if (count($matchingLogins) === 1) {
                $namesByLogin[$matchingLogins[0]][] = $optionName;
            }
        }

        return $namesByLogin;
    }
}
