<?php

use Piwik\Plugins\Marketplace\Input\PurchaseType;
use Piwik\Plugins\Marketplace\LicenseKey;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\BackgroundWarmer as MockBackgroundWarmer;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\Consumer as MockConsumer;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\FixtureRepository;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\Service as MockService;
use Piwik\Container\Container;

return array(
    'observers.global' => \Piwik\DI::add(array(
        array('Http.sendHttpRequest', \Piwik\DI::value(
            function ($url, $params, &$response, &$status, &$headers): void {
                (new FixtureRepository())->respond($url, $params, $response, $status, $headers);
            }
        )),
    )),

    'MarketplaceEndpoint' => function (Container $c) {
        // if you wonder why this here is configured here again, and the same as in `config.php`,
        // it is because someone might have overwritten MarketplaceEndpoit in local config.php and we want
        // to make sure system tests of marketplace are ran against plugins.piwik.org
        $domain = 'http://plugins.piwik.org';

        if (\Piwik\Http::isUpdatingOverHttps()) {
            $domain = str_replace('http://', 'https://', $domain);
        }

        return $domain;
    },
    'Piwik\Plugins\Marketplace\Consumer' => function (Container $c) {
        $consumerTest = $c->get('test.vars.consumer');
        $licenseKey = new LicenseKey();

        if ($consumerTest == 'validLicense') {
            $consumer = MockConsumer::buildValidLicense();
            $licenseKey->set('123456789');
        } elseif ($consumerTest == 'validLicenseNoPlugins') {
            $consumer = MockConsumer::buildValidLicenseWithoutPluginLicenses();
            $licenseKey->set('123456789');
        } elseif ($consumerTest == 'exceededLicense') {
            $consumer = MockConsumer::buildExceededLicense();
            $licenseKey->set('1234567891');
        } elseif ($consumerTest == 'expiredLicense') {
            $consumer = MockConsumer::buildExpiredLicense();
            $licenseKey->set('1234567892');
        } else {
            $consumer = MockConsumer::buildNoLicense();
            $licenseKey->set(null);
        }

        return $consumer;
    },
    'Piwik\Plugins\Marketplace\Plugins' => Piwik\DI::decorate(function ($previous, Container $c) {
        /** @var \Piwik\Plugins\Marketplace\Plugins $previous */
        $previous->setPluginsHavingUpdateCache(null);

        $pluginNames = $c->get('test.vars.mockMarketplaceAssumePluginNamesActivated');

        if (!empty($pluginNames)) {
            /** @var \Piwik\Plugins\Marketplace\Plugins $previous */
            $previous->setActivatedPluginNames($pluginNames);
        }

        return $previous;
    }),
    'Piwik\Plugins\Marketplace\BackgroundWarmer' => Piwik\DI::autowire(MockBackgroundWarmer::class),
    'Piwik\Plugins\Marketplace\Api\Client' => Piwik\DI::decorate(function ($previous) {
        /** @var \Piwik\Plugins\Marketplace\Api\Client $previous */
        $previous->clearAllCacheEntries();

        return $previous;
    }),
    'Piwik\Plugins\Marketplace\Plugins\InvalidLicenses' => Piwik\DI::decorate(function ($previous, Container $c) {

        $pluginNames = $c->get('test.vars.mockMarketplaceAssumePluginNamesActivated');

        if (!empty($pluginNames)) {
            /** @var \Piwik\Plugins\Marketplace\Plugins\InvalidLicenses $previous */
            $previous->setActivatedPluginNames($pluginNames);
            $previous->clearCache();
        }

        return $previous;
    }),
    'Piwik\Plugins\Marketplace\Api\Service' => Piwik\DI::decorate(function ($previous, Container $c) {
        if (!$c->get('test.vars.mockMarketplaceApiService')) {
            return $previous;
        }

        // for ui tests
        $service = new MockService();

        $key = new LicenseKey();
        $accessToken = $key->get();

        $service->authenticate($accessToken);

        // remove shop review embed URL and convert cover image URLs to local ones
        function updatePluginUrlsForTests(&$plugin)
        {
            if (!empty($plugin['shop']['reviews']['embedUrl'])) {
                $plugin['shop']['reviews']['embedUrl'] = '';
            }

            // preg_replace patterns. No rule for the Marketplace's own /img/categories/ cover
            // stand-ins: Plugins::addPluginCoverImage() replaces every one of them with the local
            // uncategorised.png, whatever URL they arrive under, so a local copy is never reached.
            $from = [
                '@^https?://.*?/([^/]*?)/images/([^/]*?)/(.*?)$@',
            ];
            $to = [
                'plugins/Marketplace/tests/resources/images/plugins/$1/images/$2/$3',
            ];

            if (!empty($plugin['coverImage'])) {
                $plugin['coverImage'] = preg_replace($from, $to, $plugin['coverImage'], 1);
            }

            if (!empty($plugin['screenshots']) && is_array($plugin['screenshots'])) {
                foreach ($plugin['screenshots'] as $key => $screenshotUrl) {
                    $plugin['screenshots'][$key] = preg_replace($from, $to, $screenshotUrl, 1);
                }
            }
        }

        // update URLs in production-like mock API response fixtures so that images work in tests
        // caters for a list of plugins as well as a single plugin payload content
        function updateUrlsInFixtureContent($content)
        {
            $content = json_decode($content, true);
            if (!empty($content['plugins'])) {
                foreach ($content['plugins'] as &$plugin) {
                    updatePluginUrlsForTests($plugin);
                }
            } else {
                updatePluginUrlsForTests($content);
            }
            return json_encode($content);
        }

        // The Marketplace's unfiltered plugins list already carries every paid plugin the
        // consumer's access token reveals; `purchase_type=paid` only narrows it. The fixtures are
        // split the other way round, so join them back together here. The overview requests the
        // unfiltered list alone - see `Api\Client::getWarmedOverviewLists()` - so without this no
        // paid plugin reaches the page at all, and every license state renders the same.
        function mergePaidPluginsIntoList($listContent, $paidContent)
        {
            $list = json_decode($listContent, true);
            $paid = json_decode($paidContent, true);

            $plugins = [];

            foreach ($list['plugins'] ?? [] as $plugin) {
                $plugins[$plugin['name']] = $plugin;
            }

            // the paid fixture's copy wins: it is the one carrying this consumer's license details
            foreach ($paid['plugins'] ?? [] as $plugin) {
                $plugins[$plugin['name']] = $plugin;
            }

            $list['plugins'] = array_values($plugins);

            return json_encode($list);
        }

        $isExceededUser = $c->get('test.vars.consumer') === 'exceededLicense';
        $isExpiredUser = $c->get('test.vars.consumer') === 'expiredLicense';
        $isValidUser = $c->get('test.vars.consumer') === 'validLicense';
        $isValidUserWithoutLicenses = $c->get('test.vars.consumer') === 'validLicenseNoPlugins';
        $createAccountResponseCode = (int) $c->get('test.vars.createAccountResponseCode');
        $startFreeTrialSuccess = $c->get('test.vars.startFreeTrialSuccess');
        // ['name' => ..., 'version' => ..., 'zip' => path relative to the Matomo root]: offered as an update and downloadable
        $pluginUpdate = $c->get('test.vars.mockMarketplacePluginUpdate');

        // which paid plugins fixture this consumer sees. The generic PaidPluginN info branch below
        // answers out of the same one, so a card and its modal cannot disagree. PaidPlugin1 is the
        // exception: it is served by its own info fixtures above, which can differ from this list.
        $paidPluginsFixture = function () use (
            $service,
            $isExceededUser,
            $isExpiredUser,
            $isValidUser,
            $isValidUserWithoutLicenses
        ) {
            if ($isExceededUser) {
                return 'v2.0_plugins-purchase_type-paid-num_users-201-access_token-consumer2_paid1.json';
            }

            if ($isExpiredUser) {
                return 'v2.0_plugins-purchase_type-paid-access_token-consumer1_paid2_custom1.json';
            }

            // a license key is set, so the branch below would otherwise serve the list of a consumer
            // licensing every paid plugin - which the Marketplace marks downloadable, and a
            // downloadable plugin cannot be purchased, so no plugin would be trial eligible. This
            // consumer holds no plugin license, so it sees the same rows an unlicensed one does.
            // Matches the `plugins` response of MockConsumer::buildValidLicenseWithoutPluginLicenses().
            if ($isValidUserWithoutLicenses) {
                return 'v2.0_plugins-purchase_type-paid-access_token-notexistingtoken.json';
            }

            if ($service->hasAccessToken() || $isValidUser) {
                return 'v2.0_plugins-purchase_type-paid-access_token-consumer2_paid1.json';
            }

            return 'v2.0_plugins-purchase_type-paid-access_token-notexistingtoken.json';
        };

        $service->setOnDownloadCallback(function (
            $action,
            $params,
            $postData = null,
            $url = null,
            $destinationPath = null
        ) use (
            $service,
            $isExceededUser,
            $isValidUserWithoutLicenses,
            $startFreeTrialSuccess,
            $createAccountResponseCode,
            $paidPluginsFixture,
            $pluginUpdate
        ) {
            // the plugin download carries over the action of the info request before it, so match its URL first
            if (
                !empty($pluginUpdate)
                && !empty($destinationPath)
                && strpos((string) $url, '/plugins/' . $pluginUpdate['name'] . '/download/') !== false
            ) {
                return copy(PIWIK_INCLUDE_PATH . '/' . $pluginUpdate['zip'], $destinationPath);
            }

            if (!empty($pluginUpdate) && $action === 'plugins/' . $pluginUpdate['name'] . '/info') {
                $plugin = json_decode($service->getFixtureContent('v2.0_plugins_TreemapVisualization_info.json'), true);
                $version = array_pop($plugin['versions']);
                $version['name'] = $pluginUpdate['version'];
                $version['download'] = '/api/2.0/plugins/' . $pluginUpdate['name'] . '/download/' . $pluginUpdate['version'];

                $plugin['name'] = $pluginUpdate['name'];
                $plugin['displayName'] = $pluginUpdate['name'];
                $plugin['latestVersion'] = $pluginUpdate['version'];
                $plugin['versions'] = [$version];

                return json_encode($plugin);
            }

            if ($action === 'info') {
                return $service->getFixtureContent('v2.0_info.json');
            } elseif ($action === 'consumer' && $service->getAccessToken() === 'valid') {
                return $service->getFixtureContent('v2.0_consumer-access_token-consumer2_paid1.json');
            } elseif ($action === 'consumer/validate' && $service->getAccessToken() === 'valid') {
                return $service->getFixtureContent('v2.0_consumer_validate-access_token-consumer2_paid1.json');
            } elseif ($action === 'consumer' && $service->getAccessToken() === 'invalid') {
                return $service->getFixtureContent('v2.0_consumer-access_token-notexistingtoken.json');
            } elseif ($action === 'consumer/validate' && $service->getAccessToken() === 'invalid') {
                return $service->getFixtureContent('v2.0_consumer_validate-access_token-notexistingtoken.json');
            } elseif ($action === 'plugins' && empty($params['purchase_type']) && empty($params['query'])) {
                $content = mergePaidPluginsIntoList(
                    $service->getFixtureContent('v2.0_plugins.json'),
                    $service->getFixtureContent($paidPluginsFixture())
                );
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins' && !empty($params['purchase_type']) && $params['purchase_type'] === PurchaseType::TYPE_PAID && empty($params['query'])) {
                $content = $service->getFixtureContent($paidPluginsFixture());
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'themes' && empty($params['purchase_type']) && empty($params['query'])) {
                return $service->getFixtureContent('v2.0_themes.json');
            } elseif ($action === 'plugins/Barometer/info') {
                $content = $service->getFixtureContent('v2.0_plugins_Barometer_info.json');
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins/TreemapVisualization/info') {
                $content = $service->getFixtureContent('v2.0_plugins_TreemapVisualization_info.json');
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins/PaidPlugin1/info' && $service->hasAccessToken() && $isExceededUser) {
                $content = $service->getFixtureContent('v2.0_plugins_PaidPlugin1_info-purchase_type-paid-num_users-201-access_token-consumer2_paid1.json');
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins/PaidPlugin1/info' && $isValidUserWithoutLicenses) {
                // its own info fixtures are all licensed copies, so keep the modal agreeing with the
                // card this consumer sees - see $paidPluginsFixture above
                $content = $service->getFixtureContent('v2.0_plugins_PaidPlugin1_info.json');
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins/PaidPlugin1/info' && $service->hasAccessToken()) {
                $content = $service->getFixtureContent('v2.0_plugins_PaidPlugin1_info-access_token-consumer3_paid1_custom2.json');
                return updateUrlsInFixtureContent($content);
            } elseif ($action === 'plugins/PaidPlugin1/info' && !$service->hasAccessToken()) {
                $content = $service->getFixtureContent('v2.0_plugins_PaidPlugin1_info.json');
                return updateUrlsInFixtureContent($content);
            } elseif (preg_match('@^plugins/([^/]+)/info$@', $action, $matches)) {
                // a list entry and an info response have the same shape, so serve the plugin
                // straight out of the list fixture rather than duplicating it per plugin. This
                // covers the bundles the list carries too, which the details modal needs for their
                // shop variations: the cards get those from the list, but the modal asks for the
                // plugin on its own and the card fields it falls back to hold no shop.
                $content = json_decode($service->getFixtureContent($paidPluginsFixture()), true);

                foreach ($content['plugins'] ?? [] as $plugin) {
                    if ($plugin['name'] === $matches[1]) {
                        return updateUrlsInFixtureContent(json_encode($plugin));
                    }
                }

                // a plugin the list does not carry falls through to the no-response path below,
                // the same as before this branch stopped being PaidPluginN only
            } elseif ($action === 'plugins/PaidPlugin1/freeTrial') {
                // this endpoint should only be called with "$getExtendedInfo = true"
                return [
                    'status' => $startFreeTrialSuccess ? 201 : 400,
                    'headers' => [],
                    'data' => '',
                ];
            } elseif ($action === 'createAccount') {
                $data = '';

                switch ($createAccountResponseCode) {
                    case 200:
                        $data = $service->getFixtureContent('v2.0_createAccount_ok.json');
                        break;

                    case 400:
                        $data = $service->getFixtureContent('v2.0_createAccount_invalid-email.json');
                        break;

                    case 409:
                        $data = $service->getFixtureContent('v2.0_createAccount_duplicate-email.json');
                        break;
                }

                return [
                    'status' => $createAccountResponseCode,
                    'headers' => [],
                    'data' => $data,
                ];
            } elseif ($action === 'plugins/checkUpdates') {
                $content = $service->getFixtureContent('v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json');

                if (empty($pluginUpdate)) {
                    return $content;
                }

                $updates = json_decode($content, true);
                $updates[] = [
                    'name' => $pluginUpdate['name'],
                    'version' => $pluginUpdate['version'],
                    'repositoryChangelogUrl' => '',
                ];

                return json_encode($updates);
            }
        });

        return $service;
    }),
);
