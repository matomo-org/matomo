<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Updates;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Option;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates\Updates_6_2_0_b1;
use Piwik\ViewDataTable\Manager as ViewDataTableManager;

require_once __DIR__ . '/../../../../core/Updates/6.2.0-b1.php';

/**
 * @group Updates
 */
class Updates620b1Test extends IntegrationTestCase
{
    public function testSavedViewParametersAreMovedToTheNewOptionNames(): void
    {
        UsersManagerAPI::getInstance()->addUser('alice', 'secret-password-1', 'alice@example.com');
        UsersManagerAPI::getInstance()->addUser('böb.1', 'secret-password-2', 'bob@example.com');
        UsersManagerAPI::getInstance()->addUser('carol', 'secret-password-3', 'carol@example.com');
        UsersManagerAPI::getInstance()->addUser('carol_x', 'secret-password-4', 'carolx@example.com');
        UsersManagerAPI::getInstance()->addUser('ed', 'secret-password-5', 'ed@example.com');
        UsersManagerAPI::getInstance()->addUser('ed_a.b', 'secret-password-6', 'eda@example.com');

        Option::set('viewDataTableParameters_alice_Actions.getPageUrls', '{"filter_limit":"2"}');
        Option::set('viewDataTableParameters_alice_VisitsSummary.get_VisitOverviewWithGraph', '{"flat":"1"}');
        Option::set('viewDataTableParameters_böb.1_Referrers.getAll', '{"filter_limit":"5"}');
        Option::set('viewDataTableParameters_carol_Actions.getPageTitles', '{"filter_limit":"10"}');
        // starts with login carol too, but only carol_x is followed by a report
        Option::set('viewDataTableParameters_carol_x_Actions.getPageUrls', '{"filter_limit":"25"}');
        // could belong to ed or ed_a.b
        Option::set('viewDataTableParameters_ed_a.b_Actions.getPageUrls', '{"filter_limit":"30"}');
        // gets longer than an option name can be
        $longReport = 'Actions.getPageUrls_' . str_repeat('ü', 80);
        Option::set('viewDataTableParameters_böb.1_' . $longReport, '{"filter_limit":"15"}');
        // user deleted since
        Option::set('viewDataTableParameters_dave_Actions.getPageUrls', '{"filter_limit":"50"}');
        // alice already saved this report under the new name
        Option::set('viewDataTableParameters_alice_Referrers.getAll', '{"filter_limit":"100"}');
        Option::set(ViewDataTableManager::getUserOptionNamePrefix('alice') . 'Referrers.getAll', '{"filter_limit":"500"}');

        $this->runUpdate();
        $this->runUpdate();

        $this->assertSame('{"filter_limit":"2"}', $this->getSaved('alice', 'Actions.getPageUrls'));
        $this->assertSame('{"flat":"1"}', $this->getSaved('alice', 'VisitsSummary.get_VisitOverviewWithGraph'));
        $this->assertSame('{"filter_limit":"500"}', $this->getSaved('alice', 'Referrers.getAll'));
        $this->assertSame('{"filter_limit":"5"}', $this->getSaved('böb.1', 'Referrers.getAll'));
        $this->assertSame('{"filter_limit":"15"}', $this->getSaved('böb.1', $longReport));
        $this->assertSame('{"filter_limit":"10"}', $this->getSaved('carol', 'Actions.getPageTitles'));
        $this->assertSame('{"filter_limit":"25"}', $this->getSaved('carol_x', 'Actions.getPageUrls'));
        $this->assertFalse($this->getSaved('carol', 'x_Actions.getPageUrls'));
        $this->assertFalse($this->getSaved('ed', 'a.b_Actions.getPageUrls'));
        $this->assertFalse($this->getSaved('ed_a.b', 'Actions.getPageUrls'));

        $this->assertEquals([], $this->getOptionNamesLike('viewDataTableParameters\_%'));
        $this->assertCount(7, $this->getOptionNamesLike('viewDataTableUserParameters\_%'));
    }

    public function testNothingToDoWithoutSavedViewParameters(): void
    {
        $update = new Updates_6_2_0_b1(StaticContainer::get(MigrationFactory::class));

        $this->assertSame([], $update->getMigrations(new Updater()));
    }

    /**
     * @return string|false
     */
    private function getSaved(string $login, string $reportAndContainer)
    {
        return Option::get(ViewDataTableManager::getUserOptionNamePrefix($login) . $reportAndContainer);
    }

    /**
     * @return string[]
     */
    private function getOptionNamesLike(string $pattern): array
    {
        $rows = Db::fetchAll('SELECT option_name FROM `' . Common::prefixTable('option') . '` WHERE option_name LIKE ?', [$pattern]);

        return array_column($rows, 'option_name');
    }

    private function runUpdate(): void
    {
        $update = new Updates_6_2_0_b1(StaticContainer::get(MigrationFactory::class));
        $update->doUpdate(new Updater());
        Option::clearCache();
    }
}
