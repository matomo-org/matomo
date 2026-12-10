<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Updates;

use Piwik\Container\StaticContainer;
use Piwik\Filesystem;
use Piwik\Plugins\Installation\ServerFilesGenerator;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates;

/**
 * Adds the table holding the pages whose Transitions report is pre-processed, removes release archives that earlier
 * versions decompressed during an update and did not clean up, and checks that the generated misc/.htaccess allows
 * web cron.
 */
class Updates_6_1_0_b5 extends Updates
{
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
        return [
            $this->migration->db->createTable('transitions_preprocessed_page', [
                'idpage' => 'INTEGER UNSIGNED NOT NULL AUTO_INCREMENT',
                'idsite' => 'INTEGER UNSIGNED NOT NULL',
                'url' => 'TEXT NOT NULL',
                'url_hash' => 'CHAR(40) NOT NULL',
                'created_date' => 'DATETIME NOT NULL',
                'created_by' => 'VARCHAR(100) NULL',
                'removed_date' => 'DATETIME NULL',
            ], ['idpage']),
            $this->migration->db->addUniqueKey('transitions_preprocessed_page', ['idsite', 'url_hash'], 'index_idsite_url_hash'),
            $this->migration->db->addIndex('transitions_preprocessed_page', ['idsite', 'removed_date'], 'index_idsite_removed_date'),
        ];
    }

    /**
     * @return void
     */
    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));

        /** @var string $tmpPath */
        $tmpPath = StaticContainer::get('path.tmp');

        foreach (['matomo', 'piwik'] as $flavor) {
            $directory = $tmpPath . '/latest/' . $flavor;

            // skip a recently decompressed archive, an update may still be copying from it
            $modifiedAt = @filemtime($directory);
            if (!is_link($directory) && $modifiedAt !== false && $modifiedAt < time() - 3600) {
                Filesystem::unlinkRecursive($directory, true);
            }
        }

        // web cron (misc/cron/archive.php) relies on the rule the generated misc/.htaccess now contains
        ServerFilesGenerator::createHtAccessFiles();
        if (!ServerFilesGenerator::isWebCronAllowedByHtAccess()) {
            throw new \Exception(
                'Matomo could not update misc/.htaccess. If you trigger archiving through misc/cron/archive.php'
                . ' on Apache, make the file writable and run ./console core:create-security-files.'
            );
        }
    }
}
