<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreUpdater\tests\Integration\Commands;

use Piwik\Common;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Option;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;
use Piwik\Updates\Updates_2_10_0_b5;
use Piwik\Version;

require_once PIWIK_INCLUDE_PATH . '/core/Updates/2.10.0-b5.php';

/**
 * @group CoreUpdater
 */
class UpdateTest extends ConsoleCommandTestCase
{
    public const VERSION_TO_UPDATE_FROM = '2.9.0';
    public const EXPECTED_SQL_FROM_2_10 = "UPDATE report SET reports = REPLACE(reports, 'UserSettings_getBrowserVersion', 'DevicesDetection_getBrowserVersions');";

    private $oldScriptName = null;

    public function setUp(): void
    {
        parent::setUp();

        Option::set('version_core', self::VERSION_TO_UPDATE_FROM);

        $this->oldScriptName = $_SERVER['SCRIPT_NAME'];
        $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] . " console"; // update won't execute w/o this, see Common::isRunningConsoleCommand()

        ArchiveTableCreator::clear();
        DbHelper::getTablesInstalled($forceReload = true); // force reload so internal cache in Mysql.php is refreshed
        Updates_2_10_0_b5::$archiveBlobTables = null;
    }

    public function tearDown(): void
    {
        $_SERVER['SCRIPT_NAME'] = $this->oldScriptName;

        parent::tearDown();
    }

    public function testUpdateCommandSuccessfullyExecutesUpdate()
    {
        $result = $this->applicationTester->run(array(
            'command' => 'core:update',
            '--yes' => true,
        ));

        $this->assertEquals(0, $result, $this->getCommandDisplayOutputErrorMessage());

        $this->assertDryRunExecuted($this->applicationTester->getDisplay());

        // make sure update went through
        $this->assertEquals(Version::VERSION, Option::get('version_core'));
    }

    public function testUpdateCommandDoesntExecuteSqlWhenUserSaysNo()
    {
        $this->applicationTester->setInputs(['N']);

        $result = $this->applicationTester->run(array(
            'command' => 'core:update',
        ));

        $this->assertEquals(0, $result, $this->getCommandDisplayOutputErrorMessage());

        $this->assertDryRunExecuted($this->applicationTester->getDisplay());

        // make sure update did not go through
        $this->assertEquals(self::VERSION_TO_UPDATE_FROM, Option::get('version_core'));
    }

    public function testUpdateCommandDoesNotExecuteUpdateIfPiwikUpToDate()
    {
        Option::set('version_core', Version::VERSION);

        $result = $this->applicationTester->run(array(
            'command' => 'core:update',
            '--yes' => true,
        ));

        $this->assertEquals(0, $result, $this->getCommandDisplayOutputErrorMessage());

        // check no update occurred
        self::assertStringContainsString("Everything is already up to date.", $this->applicationTester->getDisplay());
        $this->assertEquals(Version::VERSION, Option::get('version_core'));
    }

    public function testUpdateCommandReturnsCorrectExitCodeWhenErrorOccurs()
    {
        // create a blob table, then drop it manually so update 2.10.0-b10 will fail
        $tableName = ArchiveTableCreator::getBlobTable(Date::factory('2015-01-01'), true);
        Db::exec("DROP TABLE $tableName");

        $result = $this->applicationTester->run(array(
            'command' => 'core:update',
            '--yes' => true,
        ));

        $this->assertEquals(1, $result, $this->getCommandDisplayOutputErrorMessage());
        self::assertStringContainsString("Matomo could not be updated! See above for more information.", $this->applicationTester->getDisplay());
    }

    public function testUpdateCommandFailsWhenTheColumnOfADimensionCannotBeAdded()
    {
        Option::set('version_core', Version::VERSION);
        Option::delete('version_log_visit.ai_agent_name');

        // columns cannot be added to a view, so the ALTER TABLE fails on every database
        $table = Common::prefixTable('log_visit');
        Db::exec("RENAME TABLE `$table` TO `{$table}_renamed`");
        Db::exec("CREATE VIEW `$table` AS SELECT idvisit, idsite FROM `{$table}_renamed`");

        try {
            $result = $this->applicationTester->run(array(
                'command' => 'core:update',
                '--yes' => true,
            ));
        } finally {
            Db::exec("DROP VIEW `$table`");
            Db::exec("RENAME TABLE `{$table}_renamed` TO `$table`");
        }

        $display = $this->applicationTester->getDisplay();

        $this->assertEquals(1, $result, $this->getCommandDisplayOutputErrorMessage());
        self::assertStringContainsString('ADD COLUMN `ai_agent_name`', $display);
        self::assertStringContainsString("Matomo could not be updated! See above for more information.", $display);
        self::assertStringNotContainsString("Matomo has been successfully updated!", $display);
        $this->assertFalse(Option::get('version_log_visit.ai_agent_name'), 'the failed update has to run again next time');
    }

    private function assertDryRunExecuted($output)
    {
        self::assertStringContainsString("Note: this is a Dry Run", $output);
        self::assertStringContainsString(self::EXPECTED_SQL_FROM_2_10, $output);
    }
}
