<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Commands;

use Piwik\Container\StaticContainer;
use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\Feedback\Survey\CampaignRefresher;

/**
 * feedback:refresh-survey-campaigns console command, to refresh the survey campaigns by hand. The
 * hourly scheduled task refreshes them once a day without it.
 */
class RefreshSurveyCampaigns extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('feedback:refresh-survey-campaigns');
        $this->setDescription('Fetches the survey campaigns from the Marketplace, or stores none when that fails');
    }

    protected function doExecute(): int
    {
        if (!StaticContainer::get(CampaignRefresher::class)->refresh()) {
            $this->getOutput()->writeln('The survey campaigns could not be refreshed, none are stored.');

            return self::FAILURE;
        }

        $this->getOutput()->writeln('Survey campaigns refreshed.');

        return self::SUCCESS;
    }
}
