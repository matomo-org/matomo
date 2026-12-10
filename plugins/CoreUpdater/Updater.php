<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreUpdater;

use Exception;
use Piwik\CliMulti;
use Piwik\Common;
use Piwik\Config\GeneralConfig;
use Piwik\Container\StaticContainer;
use Piwik\Filechecks;
use Piwik\Filesystem;
use Piwik\Http;
use Piwik\Option;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugin\ReleaseChannels;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\Plugins\Marketplace\API as MarketplaceApi;
use Piwik\Plugins\Marketplace\Marketplace;
use Piwik\SettingsServer;
use Piwik\Translation\Translator;
use Piwik\Unzip;
use Piwik\Version;

class Updater
{
    public const OPTION_LATEST_VERSION = 'UpdateCheck_LatestVersion';
    /** Marks an update log message as a failure, so the log does not tick it off as done. */
    public const MESSAGE_FAILED_PREFIX = "\u{2717} ";
    public const PATH_TO_EXTRACT_LATEST_VERSION = '/latest/';
    public const DOWNLOAD_TIMEOUT = 720;
    private const EXTRACTION_DIRECTORY_PREFIX = 'release-';

    private Translator $translator;

    private ReleaseChannels $releaseChannels;

    /**
     * @var string
     */
    private $tmpPath;

    public function __construct(Translator $translator, ReleaseChannels $releaseChannels, $tmpPath)
    {
        $this->translator = $translator;
        $this->releaseChannels = $releaseChannels;
        $this->tmpPath = $tmpPath;
    }

    /**
     * Returns the latest available version number. Does not perform a check whether a later version is available.
     *
     * @return false|string
     */
    public function getLatestVersion()
    {
        return Option::get(self::OPTION_LATEST_VERSION);
    }

    /**
     * @return bool
     */
    public function isNewVersionAvailable()
    {
        $latestVersion = self::getLatestVersion();
        return $latestVersion && version_compare(Version::VERSION, $latestVersion) === -1;
    }

    /**
     * Update Piwik codebase by downloading and installing the latest version.
     *
     * @return string[] Return an array of messages for the user.
     * @throws ArchiveDownloadException
     * @throws UpdaterException
     * @throws Exception
     */
    public function updatePiwik()
    {
        if (!$this->isNewVersionAvailable()) {
            throw new Exception($this->translator->translate('CoreUpdater_ExceptionAlreadyLatestVersion', Version::VERSION));
        }

        SettingsServer::setMaxExecutionTime(0);

        $newVersion = $this->getLatestVersion();
        $url = $this->getArchiveUrl($newVersion);
        $messages = [];

        $pluginManager = PluginManager::getInstance();
        $activatedPlugins = $pluginManager->getActivatedPlugins();
        Option::set('OneClickUpdate_ActivatedPlugins', json_encode($activatedPlugins));

        // unpack into a randomly named directory, removed at the end of the update
        $extractionPath = $this->tmpPath . self::PATH_TO_EXTRACT_LATEST_VERSION . self::EXTRACTION_DIRECTORY_PREFIX
            . Common::getRandomString(32) . '/';

        try {
            $archiveFile = $this->downloadArchive($newVersion, $url);
            $messages[] = $this->translator->translate('CoreUpdater_DownloadingUpdateFromX', $url);

            $extractedArchiveDirectory = $this->decompressArchive($archiveFile, $extractionPath);
            $messages[] = $this->translator->translate('CoreUpdater_UnpackingTheUpdate');

            $this->verifyDecompressedArchive($extractedArchiveDirectory);
            $messages[] = $this->translator->translate('CoreUpdater_VerifyingUnpackedFiles');

            $this->installNewFiles($extractedArchiveDirectory);
            $messages[] = $this->translator->translate('CoreUpdater_InstallingTheLatestVersion');
        } catch (ArchiveDownloadException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new UpdaterException($e, $messages);
        } finally {
            Filesystem::unlinkRecursive($extractionPath, true);
        }

        $validFor10Minutes = time() + (60 * 10);
        $nonce = Common::generateUniqId();
        Option::set('NonceOneClickUpdatePartTwo', json_encode(['nonce' => $nonce, 'ttl' => $validFor10Minutes]));

        $cliMulti = new CliMulti();
        $responses = $cliMulti->request(['?module=CoreUpdater&action=oneClickUpdatePartTwo&nonce=' . $nonce]);

        if (!empty($responses)) {
            $rawResponseCliMulti = array_shift($responses);
            $responseCliMulti = @json_decode($rawResponseCliMulti, $assoc = true);
            if (is_array($responseCliMulti)) {
                // we expect a json encoded array response from oneClickUpdatePartTwo. Otherwise something went wrong.
                $messages = array_merge($messages, $responseCliMulti);
            } else {
                // there was likely an error eg such as an invalid ssl certificate... let's try executing it directly
                // in case this works. For example $response is in this case not an array but a string because the "communication"
                // with the controller went wrong: "Got invalid response from API request: https://ABC/?module=CoreUpdater&action=oneClickUpdatePartTwo&nonce=ABC. Response was \'curl_exec: SSL certificate problem: unable to get local issuer certificate. Hostname requested was: ABC"
                try {
                    $response = $this->oneClickUpdatePartTwo($newVersion);
                    if (!empty($response) && is_array($response)) {
                        $messages = array_merge($messages, $response);
                    }
                } catch (\Throwable $e) {
                    // ignore any error should this fail too. this might be the case eg if
                    // the user upgrades from one major version to another major version
                    $reason = is_string($rawResponseCliMulti) ? trim(strip_tags($rawResponseCliMulti)) : '';
                    if ($reason !== '') {
                        // show why the original request failed eg invalid ssl certificate
                        $messages[] = self::MESSAGE_FAILED_PREFIX . mb_substr($reason, 0, 500);
                    }
                }
            }
        }

        return $messages;
    }

    public function oneClickUpdatePartTwo($newVersion = null)
    {
        $messages = [];

        if (!Marketplace::isMarketplaceEnabled()) {
            $messages[] = 'Marketplace is disabled. Not updating any plugins.';
            // prevent error Entry "Piwik\Plugins\Marketplace\Api\Client" cannot be resolved: Entry "Piwik\Plugins\Marketplace\Api\Service" cannot be resolved
        } else {
            if (!isset($newVersion)) {
                $newVersion = Version::VERSION;
            }

            // we also need to make sure to create a new instance here as otherwise we would change the "global"
            // environment, but we only want to change piwik version temporarily for this task here
            $environment = StaticContainer::getContainer()->make('Piwik\Plugins\Marketplace\Environment');
            $environment->setPiwikVersion($newVersion);
            /** @var \Piwik\Plugins\Marketplace\Api\Client $marketplaceClient */
            $marketplaceClient = StaticContainer::getContainer()->make('Piwik\Plugins\Marketplace\Api\Client', [
                'environment' => $environment,
            ]);

            try {
                $messages[]    = $this->translator->translate('CoreUpdater_CheckingForPluginUpdates');
                $pluginManager = PluginManager::getInstance();
                $pluginManager->loadAllPluginsAndGetTheirInfo();
                $loadedPlugins = $pluginManager->getLoadedPlugins();

                $marketplaceClient->clearAllCacheEntries();
                $pluginsWithUpdate = $marketplaceClient->checkUpdates($loadedPlugins);

                foreach ($pluginsWithUpdate as $pluginWithUpdate) {
                    $pluginName      = $pluginWithUpdate['name'];
                    $messages[]      = $this->translator->translate(
                        'CoreUpdater_UpdatingPluginXToVersionY',
                        [$pluginName, $pluginWithUpdate['version']]
                    );

                    try {
                        $pluginInstaller = new PluginInstaller($marketplaceClient);
                        $pluginInstaller->installOrUpdatePluginFromMarketplace($pluginName);
                    } catch (\Throwable $e) {
                        // one plugin that cannot be updated - an expired or missing license being the
                        // common case - must not keep the remaining ones on their old version
                        $messages[] = self::MESSAGE_FAILED_PREFIX . $this->translator->translate(
                            'CoreUpdater_UpdatingPluginXFailedY',
                            [$pluginName, $e->getMessage()]
                        );
                    }
                }
            } catch (MarketplaceApi\Exception $e) {
                // there is a problem with the connection to the server, so no plugin can be updated
                // in this run - report it instead of letting the update look like it found nothing
                $messages[] = self::MESSAGE_FAILED_PREFIX
                    . $this->translator->translate('CoreUpdater_CheckingForPluginUpdatesFailed', $e->getMessage());
            } catch (Exception $e) {
                throw new UpdaterException($e, $messages);
            }
        }

        // get a list of previously activated plugins and try to reactivate them if there are no missing requirements
        $previouslyActivePlugins = Option::get('OneClickUpdate_ActivatedPlugins');
        if (false !== $previouslyActivePlugins) {
            $previouslyActivePlugins = json_decode($previouslyActivePlugins, true);
        } else {
            $previouslyActivePlugins = [];
        }
        Option::delete('OneClickUpdate_ActivatedPlugins');

        $reactivatedPlugins = [];
        if (!empty($previouslyActivePlugins)) {
            $pluginManager = PluginManager::getInstance();
            foreach ($previouslyActivePlugins as $previouslyActivePluginName) {
                if (!$pluginManager->isPluginActivated($previouslyActivePluginName)) {
                    try {
                        $plugin = $pluginManager->loadPlugin($previouslyActivePluginName);
                        if (empty($plugin->getMissingDependencies($newVersion))) {
                            $pluginManager->activatePlugin($previouslyActivePluginName);
                            $reactivatedPlugins[] = $previouslyActivePluginName;
                        }
                    } catch (\Throwable $e) {
                        // noop - we will try to reactivate other plugins in the list.
                    }
                }
            }
        }

        if (!empty($reactivatedPlugins)) {
            $messages[] = $this->translator->translate('CoreUpdater_ReactivatedPlugins', implode(', ', $reactivatedPlugins));
        }

        try {
            // incompatible plugins may have already been disabled in oneClickUpdatePartTwo
            // if this might have failed we try it here again.
            $disabledPluginNames = $this->disableIncompatiblePlugins($newVersion);
            if (!empty($disabledPluginNames)) {
                $messages[] = $this->translator->translate('CoreUpdater_DisablingIncompatiblePlugins', implode(', ', $disabledPluginNames));
            }
        } catch (\Throwable $e) {
            throw new UpdaterException($e, $messages);
        }

        Filesystem::deleteAllCacheOnUpdate();

        return $messages;
    }

    protected function downloadArchive($version, $url)
    {
        $path = $this->tmpPath . self::PATH_TO_EXTRACT_LATEST_VERSION;
        $archiveFile = $path . 'latest.zip';

        Filechecks::dieIfDirectoriesNotWritable(array($path));

        $url .= '?cb=' . $version;

        try {
            Http::fetchRemoteFile($url, $archiveFile, 0, self::DOWNLOAD_TIMEOUT);
        } catch (Exception $e) {
            // A specific exception so the controller can tell a download failure apart from later
            // errors and show the matching terminal error screen (secure HTTPS vs generic).
            throw new ArchiveDownloadException($e);
        }

        return $archiveFile;
    }

    private function decompressArchive(string $archiveFile, string $extractionPath): string
    {
        $this->removePreviousExtractions();

        $archive = Unzip::factory('PclZip', $archiveFile);
        $archiveFiles = $archive->extract($extractionPath);

        if (0 == $archiveFiles) {
            throw new Exception($this->translator->translate('CoreUpdater_ExceptionArchiveIncompatible', $archive->errorInfo()));
        }

        if (0 == count($archiveFiles)) {
            throw new Exception($this->translator->translate('CoreUpdater_ExceptionArchiveEmpty'));
        }

        unlink($archiveFile);

        foreach (['piwik', 'matomo'] as $flavor) {
            $extractedArchiveDirectory = $extractionPath . $flavor;
            if (file_exists($extractedArchiveDirectory)) {
                return $extractedArchiveDirectory;
            }
        }

        throw new \Exception('Could not find matomo or piwik directory in downloaded archive!');
    }

    /**
     * Removes archives decompressed by earlier updates.
     */
    private function removePreviousExtractions(): void
    {
        $latestPath = $this->tmpPath . self::PATH_TO_EXTRACT_LATEST_VERSION;

        foreach (@scandir($latestPath) ?: [] as $entry) {
            if (
                $entry !== 'piwik'
                && $entry !== 'matomo'
                && !str_starts_with($entry, self::EXTRACTION_DIRECTORY_PREFIX)
            ) {
                continue;
            }

            $directory = $latestPath . $entry;

            // skip a recently decompressed archive, another update may still be using it
            $modifiedAt = @filemtime($directory);
            if (is_dir($directory) && !is_link($directory) && $modifiedAt !== false && $modifiedAt < time() - 3600) {
                Filesystem::unlinkRecursive($directory, true);
            }
        }
    }

    private function verifyDecompressedArchive($extractedArchiveDirectory)
    {
        $someExpectedFiles = array(
            '/config/global.ini.php',
            '/index.php',
            '/core/Piwik.php',
            '/piwik.php',
            '/matomo.php',
            '/plugins/API/API.php',
        );
        foreach ($someExpectedFiles as $file) {
            if (!is_file($extractedArchiveDirectory . $file)) {
                throw new Exception($this->translator->translate('CoreUpdater_ExceptionArchiveIncomplete', $file));
            }
        }
    }

    private function disableIncompatiblePlugins($version)
    {
        $pluginManager = PluginManager::getInstance();
        $plugins = $pluginManager->getLoadedPlugins();
        foreach ($plugins as $plugin) {
            $plugin->reloadPluginInformation();
        }

        $incompatiblePlugins = $this->getIncompatiblePlugins($version);
        $disabledPluginNames = array();

        foreach ($incompatiblePlugins as $plugin) {
            $name = $plugin->getPluginName();
            PluginManager::getInstance()->deactivatePlugin($name);
            $disabledPluginNames[] = $name;
        }

        return $disabledPluginNames;
    }

    /**
     * Some dependency classes move to a different file path between Matomo major versions (for example
     * psr/log moved from Psr/Log to src). Loading them now - while the current files are still in place -
     * keeps them available to this already running process after installNewFiles() has replaced the files.
     * Otherwise the initialised autoloader can no longer resolve them from their old paths and the rest of
     * the update request fails (e.g. "Class Psr\Log\NullLogger not found").
     *
     * This is only needed for the one-click update from Matomo 5 to Matomo 6 (the upgrade in which psr/log
     * relocates). It can be removed again in Matomo 6: once an install runs Matomo 6 the classes are already
     * at their new location, so no preloading is required for subsequent updates.
     */
    private function preloadRelocatedClasses(): void
    {
        $classesToPreload = [
            'Psr\Log\LoggerInterface',
            'Psr\Log\AbstractLogger',
            'Psr\Log\NullLogger',
            'Psr\Log\LoggerTrait',
            'Psr\Log\LogLevel',
            'Psr\Log\InvalidArgumentException',
            'Psr\Log\LoggerAwareInterface',
            'Psr\Log\LoggerAwareTrait',
        ];

        foreach ($classesToPreload as $classToPreload) {
            class_exists($classToPreload) || interface_exists($classToPreload) || trait_exists($classToPreload);
        }
    }

    private function installNewFiles($extractedArchiveDirectory)
    {
        // Load classes that move to a different file path in the new version before any files are replaced.
        $this->preloadRelocatedClasses();

        $model = new Model();

        // Check if the target directories are writable
        $this->checkFolderPermissions($extractedArchiveDirectory, PIWIK_INCLUDE_PATH);

        /*
         * Copy all files to PIWIK_INCLUDE_PATH.
         * These files are accessed through the dispatcher.
         */
        Filesystem::copyRecursive($extractedArchiveDirectory, PIWIK_INCLUDE_PATH);
        $model->removeGoneFiles($extractedArchiveDirectory, PIWIK_INCLUDE_PATH);

        /*
         * These files are visible in the web root and are generally
         * served directly by the web server.  May be shared.
         */
        /** @var string $includePath */
        $includePath = PIWIK_INCLUDE_PATH;
        /** @var string $documentRoot */
        $documentRoot = PIWIK_DOCUMENT_ROOT;
        if ($includePath !== $documentRoot) {
            // Copy PHP files that expect to be in the document root
            $specialCases = array(
                '/index.php',
                '/piwik.php',
                '/js/index.php',
            );

            foreach ($specialCases as $file) {
                Filesystem::copy($extractedArchiveDirectory . $file, PIWIK_DOCUMENT_ROOT . $file);
            }

            // Copy the non-PHP files (e.g., images, css, javascript)
            Filesystem::copyRecursive($extractedArchiveDirectory, PIWIK_DOCUMENT_ROOT, true);
            $model->removeGoneFiles($extractedArchiveDirectory, PIWIK_DOCUMENT_ROOT);
        }

        Filesystem::clearPhpCaches();
    }

    /**
     * @param string $version
     * @return string
     */
    public function getArchiveUrl($version)
    {
        $channel = $this->releaseChannels->getActiveReleaseChannel();
        $url = $channel->getDownloadUrlWithoutScheme($version);

        return ($this->isUpdatingOverSecureConnection() ? 'https' : 'http') . $url;
    }

    /**
     * Whether the update archive is downloaded over a secure HTTPS connection.
     *
     * The update is always fetched over HTTPS. Plain HTTP is used only when an administrator
     * explicitly enables it via the force_matomo_http_request config option, e.g. for environments
     * where HTTPS to matomo.org cannot be used.
     */
    public function isUpdatingOverSecureConnection(): bool
    {
        return !GeneralConfig::getBoolConfigValue('force_matomo_http_request', false);
    }

    private function getIncompatiblePlugins($piwikVersion)
    {
        return PluginManager::getInstance()->getIncompatiblePlugins($piwikVersion);
    }


    /**
     * check if the target file directory is writeable
     * @param string $source
     * @param string $target
     * @throws Exception
     */
    private function checkFolderPermissions($source, $target)
    {
        $wrongPermissionDir = [];
        if (is_dir($source)) {
            $d = dir($source);
            while (false !== ($entry = $d->read())) {
                if ($entry == '.' || $entry == '..') {
                    continue;
                }
                $sourcePath = $source . '/' . $entry;
                if (is_dir($sourcePath) && !is_writable($target . '/' . $entry)) {
                    //add the wrong permission to the array
                    $wrongPermissionDir[] = $target . '/' . $entry;
                }
            }
        }

        if (!empty($wrongPermissionDir)) {
            throw new Exception($this->translator->translate(
                'CoreUpdater_ExceptionDirWrongPermission',
                implode(', ', $wrongPermissionDir)
            ));
        }
    }
}
