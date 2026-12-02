<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Framework;

use Piwik\Piwik;
use Piwik\Plugins\Comments\ReferenceType;
use Piwik\SettingsPiwik;
use Piwik\Url;

/**
 * A reference type for the tests, so they don't depend on a plugin that owns real objects.
 *
 * - `missing` does not exist;
 * - an id starting with `site2-` only exists on website 2;
 * - an id starting with `private-` is only visible to super users (also for emails).
 */
class TestReferenceType extends ReferenceType
{
    public const ID = 'testobject';

    public function getId(): string
    {
        return self::ID;
    }

    public function getLabel(): string
    {
        return 'test object';
    }

    public function checkAccess(int $idSite, string $referenceId): void
    {
        Piwik::checkUserHasViewAccess($idSite);
        if ($referenceId === 'missing' || (strpos($referenceId, 'site2-') === 0) !== ($idSite === 2)) {
            throw new \InvalidArgumentException('Test object not found');
        }
        if (strpos($referenceId, 'private-') === 0) {
            Piwik::checkUserHasSuperUserAccess();
        }
    }

    public function getTitle(int $idSite, string $referenceId): string
    {
        return 'Test object ' . $referenceId . ' <b>bold</b>';
    }

    public function getUrl(int $idSite, string $referenceId): string
    {
        return SettingsPiwik::getPiwikUrl() . 'index.php?module=CoreHome&action=index&idSite=' . $idSite
            . '#?' . Url::getQueryStringFromParameters(['idSite' => $idSite, 'testObject' => $referenceId]);
    }

    public function isVisibleToUser(int $idSite, string $referenceId, string $login): bool
    {
        if (strpos($referenceId, 'private-') !== 0) {
            return true;
        }

        return in_array($login, ['superuser', 'super2'], true);
    }

    /**
     * Ids in {@see $deleted} are gone (set by the tests).
     */
    public function getExistingReferenceIds(int $idSite, array $referenceIds): array
    {
        return array_values(array_filter($referenceIds, static fn ($id) => !in_array($id, self::$deleted, true) && $id !== 'missing'));
    }

    /**
     * @var string[] objects the tests deleted
     */
    public static array $deleted = [];
}
