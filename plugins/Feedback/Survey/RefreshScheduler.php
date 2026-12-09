<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\CliMulti;
use Piwik\CliMulti\CliPhp;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Option;

/**
 * Decides, from the hourly scheduled task, when the survey campaigns are refreshed.
 *
 * Each installation picks a random hour of the day (UTC) once and refreshes in that hour, so the
 * installations' requests are spread over the whole day instead of all reaching the Marketplace in
 * the same hour. Where it can, the scheduled run starts a detached
 * `feedback:refresh-survey-campaigns` process at once, so the run itself never waits on the
 * Marketplace. Nothing waits in the background beforehand, so there is no sleeping process that a
 * scheduler unit could kill on exit.
 *
 * @internal
 */
class RefreshScheduler
{
    /**
     * An hour short of a day, so that the run in the chosen hour finds yesterday's list due even
     * when it ran a little earlier in the hour than yesterday's.
     */
    public const REFRESH_AFTER_SECONDS = 23 * 3600;

    /**
     * When the chosen hour's refresh did not happen, because nothing drove the scheduler in that
     * hour or the spawned process did not complete, the next run after this refreshes itself, so
     * the list does not go stale.
     */
    public const CATCH_UP_AFTER_SECONDS = 25 * 3600;

    private const HOUR_OPTION = 'Feedback.surveyCampaigns.refreshHour';

    private CampaignStore $store;

    private CampaignRefresher $refresher;

    private CliPhp $cliPhp;

    private LoggerInterface $logger;

    public function __construct(CampaignStore $store, CampaignRefresher $refresher, CliPhp $cliPhp, LoggerInterface $logger)
    {
        $this->store = $store;
        $this->refresher = $refresher;
        $this->cliPhp = $cliPhp;
        $this->logger = $logger;
    }

    /**
     * Called every hour. In this installation's hour, once the list is due, starts the refresh in
     * the background, or refreshes in this run where nothing can be started. A refresh that did
     * not happen in that hour is made in this run once the list is overdue.
     */
    public function check(): void
    {
        $now = Date::getNowTimestamp();
        $refreshedAt = $this->store->getRefreshedAt();
        $age = null === $refreshedAt ? null : $now - $refreshedAt;

        if (null !== $age && $age < self::REFRESH_AFTER_SECONDS) {
            return;
        }

        if (null !== $age && $age >= self::CATCH_UP_AFTER_SECONDS) {
            // refreshed here rather than spawned again: a spawned one may be what did not complete
            $this->refresher->refresh();

            return;
        }

        if ((int) gmdate('G', $now) !== $this->getRefreshHour()) {
            return;
        }

        if ($this->canSpawn()) {
            if (null === $refreshedAt) {
                // so that the catch-up above applies if the spawned process never completes, as
                // under a scheduler unit that kills its children on exit
                $this->store->saveEmpty();
            }

            $this->spawn();

            return;
        }

        // without internet features this stores the empty list and sends nothing
        $this->refresher->refresh();
    }

    /**
     * The hour of the day (UTC, 0 to 23) this installation refreshes in, chosen once at random.
     */
    public function getRefreshHour(): int
    {
        $hour = $this->fetchRefreshHour();

        if (null === $hour || $hour < 0 || $hour > 23) {
            $hour = $this->getRandomHour();
            $this->saveRefreshHour($hour);
        }

        return $hour;
    }

    /**
     * Separated, like the methods below, so a test can pin it.
     */
    protected function getRandomHour(): int
    {
        return random_int(0, 23);
    }

    protected function fetchRefreshHour(): ?int
    {
        $value = Option::get(self::HOUR_OPTION);

        return false === $value ? null : (int) $value;
    }

    protected function saveRefreshHour(int $hour): void
    {
        Option::set(self::HOUR_OPTION, (string) $hour);
    }

    protected function canSpawn(): bool
    {
        /** @var CliMulti $cliMulti */
        $cliMulti = StaticContainer::get(CliMulti::class);

        // the property, not supportsAsync(): the constructor already worked it out
        return true === $cliMulti->supportsAsync && '' !== $this->getPhpBinary();
    }

    /**
     * Runs the command. Separated so a test can read what would be run without running it.
     */
    protected function execute(string $command): void
    {
        shell_exec($command);
    }

    private function getPhpBinary(): string
    {
        return (string) $this->cliPhp->findPhpBinary();
    }

    private function spawn(): void
    {
        $command = $this->buildCommand();

        // the command discards both streams, so this is the only trace that a refresh was started
        $this->logger->debug('Refreshing the survey campaigns in the background: {command}', [
            'command' => $command,
        ]);

        $this->execute($command);
    }

    private function buildCommand(): string
    {
        // without this the child resolves no hostname and falls back to config/config.ini.php, so
        // on a per-hostname-config install it would refresh a different instance than this one.
        // Same guard as the Marketplace plugin's BackgroundWarmer.
        $domain = Config::getLocalConfigPath() === Config::getDefaultLocalConfigPath()
            ? ''
            : Config::getHostname();
        $domainArg = !empty($domain) ? '--matomo-domain=' . escapeshellarg($domain) . ' ' : '';

        return sprintf(
            '%s %s %sfeedback:refresh-survey-campaigns > /dev/null 2>&1 &',
            // escapeshellcmd(), not escapeshellarg(): findPhpBinary() returns the binary with its
            // own arguments attached ("/usr/bin/php8.4 -q"), which must stay separate words
            escapeshellcmd($this->getPhpBinary()),
            escapeshellarg(PIWIK_INCLUDE_PATH . '/console'),
            $domainArg
        );
    }
}
