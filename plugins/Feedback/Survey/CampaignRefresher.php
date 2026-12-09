<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Http;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\SettingsPiwik;

/**
 * Fetches the survey campaigns from the Marketplace and replaces the stored list with them.
 *
 * The request is a plain GET of the same URL on every installation, without any parameter, so the
 * Marketplace can serve one cached response to all of them. Unlike the Marketplace plugin's API
 * client, a failed refresh keeps nothing of the previous list: an outdated campaign must not be
 * shown because the Marketplace could not be asked.
 *
 * @internal
 */
class CampaignRefresher
{
    private const TIMEOUT_SECONDS = 10;

    private CampaignStore $store;

    private CampaignParser $parser;

    private LoggerInterface $logger;

    private string $url;

    /**
     * @param string $url the `Feedback.surveyCampaignsUrl` DI entry, see config/config.php
     */
    public function __construct(CampaignStore $store, CampaignParser $parser, LoggerInterface $logger, string $url)
    {
        $this->store = $store;
        $this->parser = $parser;
        $this->logger = $logger;
        $this->url = $url;
    }

    /**
     * Returns whether the campaigns were received. Otherwise the stored list is now empty.
     */
    public function refresh(): bool
    {
        if (!$this->isInternetEnabled()) {
            $this->store->saveEmpty();

            return false;
        }

        try {
            $parsed = $this->parser->parse($this->fetch());
        } catch (\Throwable $e) {
            $this->store->saveEmpty();
            $this->logger->info('Could not refresh the survey campaigns: {message}', [
                'message' => $e->getMessage(),
                'ignoreInScreenWriter' => true,
            ]);

            return false;
        }

        $this->store->save($parsed);

        /**
         * Triggered after the survey campaigns were received from the Marketplace and stored.
         * Not triggered when a refresh fails, or when internet features are disabled, which both
         * leave the stored list empty.
         *
         * Read the stored campaigns from {@link CampaignStore}.
         *
         * @internal
         */
        Piwik::postEvent('Feedback.surveyCampaignsRefreshed');

        return true;
    }

    /**
     * @throws \Exception if the Marketplace cannot be reached or does not answer with 200
     */
    protected function fetch(): string
    {
        $response = Http::sendHttpRequest(
            $this->url,
            self::TIMEOUT_SECONDS,
            // fixed, so that a refresh from a web request does not forward the visitor's user agent
            'Matomo',
            null,
            0,
            false,
            false,
            true
        );

        $status = (int) ($response['status'] ?? 0);

        if (200 !== $status) {
            throw new \Exception(sprintf('the Marketplace answered with HTTP status %d', $status));
        }

        return (string) ($response['data'] ?? '');
    }

    protected function isInternetEnabled(): bool
    {
        return SettingsPiwik::isInternetEnabled();
    }
}
