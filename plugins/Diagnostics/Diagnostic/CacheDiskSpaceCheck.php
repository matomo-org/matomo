<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Diagnostics\Diagnostic;

use Piwik\Metrics\Formatter;
use Piwik\Translation\Translator;

/**
 * Checks that the filesystem holding Matomo's cache directory has enough free disk space.
 *
 * If the disk runs out of space while Matomo writes its cache files, Matomo can stop working
 * until the cache files are deleted manually.
 */
class CacheDiskSpaceCheck implements Diagnostic
{
    public const MIN_FREE_SPACE_MB = 100;

    private Translator $translator;

    /**
     * Path to the cache directory.
     * @var string
     */
    private $cachePath;

    /**
     * @param string $cachePath Path to the cache directory.
     */
    public function __construct(Translator $translator, $cachePath)
    {
        $this->translator = $translator;
        $this->cachePath = $cachePath;
    }

    public function execute()
    {
        $freeBytes = $this->getFreeDiskSpaceInBytes();

        if ($freeBytes === null) {
            return array(); // free disk space cannot be determined on this system
        }

        $label = $this->translator->translate('Diagnostics_CacheDiskSpace');

        if ($freeBytes >= self::MIN_FREE_SPACE_MB * 1024 * 1024) {
            return array(DiagnosticResult::singleResult($label, DiagnosticResult::STATUS_OK));
        }

        // round down so a value just below the threshold is never displayed as the threshold itself
        $megabyte = 1024 * 1024;
        $displayedBytes = floor($freeBytes / $megabyte * 10) / 10 * $megabyte;
        $formatter = new Formatter();
        $freeSpace = $formatter->getPrettySizeFromBytes($displayedBytes, null, 1);
        $comment = sprintf(
            '%s<br />%s',
            $freeSpace,
            $this->translator->translate(
                'Diagnostics_CacheDiskSpaceWarning',
                array(self::MIN_FREE_SPACE_MB . ' MB', '<code>' . htmlspecialchars($this->cachePath, ENT_QUOTES, 'UTF-8') . '</code>')
            )
        );

        return array(DiagnosticResult::singleResult($label, DiagnosticResult::STATUS_WARNING, $comment));
    }

    /**
     * @return float|null Free bytes on the filesystem of the cache directory, or null if unknown.
     */
    protected function getFreeDiskSpaceInBytes()
    {
        if (!function_exists('disk_free_space') || !is_dir($this->cachePath)) {
            return null;
        }

        $freeBytes = @disk_free_space($this->cachePath);

        return $freeBytes === false ? null : $freeBytes;
    }
}
