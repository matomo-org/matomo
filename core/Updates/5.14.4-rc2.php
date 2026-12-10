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
use Piwik\Updates;

/**
 * Removes release archives that earlier versions decompressed during an update and did not clean up,
 * and checks that the generated misc/.htaccess allows web cron.
 */
class Updates_5_14_4_rc2 extends Updates
{
    /**
     * @return void
     */
    public function doUpdate(Updater $updater)
    {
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
