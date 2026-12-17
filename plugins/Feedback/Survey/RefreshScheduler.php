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
     * In the chosen hour itself a refresh is spawned again, unless the list is older than this:
     * then the spawned one is what did not complete, as when a scheduler unit that only runs in
     * that hour kills its children on exit, and the run refreshes itself.
     */
    public const CATCH_UP_AFTER_SECONDS = 25 * 3600;

    private const HOUR_OPTION = 'Feedback.surveyCampaigns.refreshHour';

    private CampaignStore $store;

    private CampaignRefresher $refresher;

    private MetricResults $metricResults;

    private MetricEvaluator $metricEvaluator;

    private CliPhp $cliPhp;

    private LoggerInterface $logger;

    public function __construct(
        CampaignStore $store,
        CampaignRefresher $refresher,
        MetricResults $metricResults,
        MetricEvaluator $metricEvaluator,
        CliPhp $cliPhp,
        LoggerInterface $logger
    ) {
        $this->store = $store;
        $this->refresher = $refresher;
        $this->metricResults = $metricResults;
        $this->metricEvaluator = $metricEvaluator;
        $this->cliPhp = $cliPhp;
        $this->logger = $logger;
    }

    /**
     * Called every hour. In this installation's hour, unless the list was already refreshed in
     * that hour, starts the refresh in the background, or refreshes in this run where nothing can
     * be started. In any other hour, when that hour's refresh did not happen since it last began,
     * because nothing drove the scheduler then or the spawned process did not complete, this run
     * refreshes itself. When no refresh is due, it runs again an evaluation of the metric rules
     * that did not finish, a limited number of times ({@link MetricResults::needsEvaluation()}).
     */
    public function check(): void
    {
        $now = Date::getNowTimestamp();
        $refreshedAt = $this->store->getRefreshedAt();

        if (null === $refreshedAt) {
            // so that the catch-up below applies to an installation whose scheduler never runs in
            // its hour, and to one whose spawned process never completes, as under a scheduler unit
            // that kills its children on exit. $refreshedAt stays null: the list is still due.
            $this->store->saveEmpty();
        }

        $hourStart = $now - $now % 3600;
        $hoursSinceOwnHour = ((int) gmdate('G', $now) - $this->getRefreshHour() + 24) % 24;
        $ownHourStart = $hourStart - $hoursSinceOwnHour * 3600;

        if (
            null !== $refreshedAt
            && (($hoursSinceOwnHour > 0 && $refreshedAt < $ownHourStart)
                || $now - $refreshedAt >= self::CATCH_UP_AFTER_SECONDS)
        ) {
            // refreshed here rather than spawned: a spawned one may be what did not complete
            $this->refresher->refresh();

            return;
        }

        // due by the start of the hour, not by age: after a catch-up later in the day, an age
        // threshold would skip the next own hour and every refresh would become a catch-up
        if ($hoursSinceOwnHour > 0 || (null !== $refreshedAt && $refreshedAt >= $ownHourStart)) {
            // the list was stored, but its metric rules' evaluation may not have finished, eg in a
            // spawned process killed meanwhile, which the list's refreshedAt does not show
            if ($this->metricResults->needsEvaluation()) {
                $this->metricEvaluator->evaluate(true);
            }

            return;
        }

        if ($this->canSpawn()) {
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
        $stored = $this->fetchRefreshHour();
        // a plain (int) cast would turn a corrupt value into 0, a valid hour
        $hour = null !== $stored && ctype_digit($stored) ? (int) $stored : null;

        if (null === $hour || $hour > 23) {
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

    protected function fetchRefreshHour(): ?string
    {
        $value = Option::get(self::HOUR_OPTION);

        return false === $value ? null : (string) $value;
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
