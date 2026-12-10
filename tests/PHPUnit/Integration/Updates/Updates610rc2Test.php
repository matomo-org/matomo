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
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Option;
use Piwik\Plugins\Marketplace\PluginTrial\DecisionNotifications;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates\Updates_6_1_0_rc2;

require_once __DIR__ . '/../../../../core/Updates/6.1.0-rc2.php';

/**
 * @group Updates
 */
class Updates610rc2Test extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // the request table as the 6.0.0-b6 update created it
        $requestTable = Common::prefixTable('plugin_trial_request');
        Db::query('DROP TABLE IF EXISTS ' . Common::prefixTable('plugin_request_decision'));
        Db::query("ALTER TABLE `$requestTable` DROP INDEX index_iddecision_plugin_name, DROP COLUMN request_type, DROP COLUMN message, DROP COLUMN iddecision, DROP COLUMN display_name");
    }

    public function tearDown(): void
    {
        // recreated from the install schema, so a failed update does not leave the old columns to the tests after this one
        Db::query('DROP TABLE IF EXISTS ' . Common::prefixTable('plugin_trial_request') . ', ' . Common::prefixTable('plugin_request_decision'));
        DbHelper::createTables();

        parent::tearDown();
    }

    public function testRequestsBecomePendingTrialsAndThoseOfActivatedPluginsAreApproved(): void
    {
        $this->addRequest('PendingPlugin', 'alice', '2026-10-05 10:00:00');
        $this->addRequest('PendingPlugin', 'bob', '2026-10-06 10:00:00');
        // fulfilled before the plugin was requested again on 2026-10-05
        $this->addRequest('RequestedAgainPlugin', 'alice', '2026-09-01 10:00:00');
        $this->addRequest('RequestedAgainPlugin', 'bob', '2026-10-05 10:00:00');
        $this->addRequest('ActivatedPlugin', 'alice', '2026-09-01 10:00:00');
        $this->addRequest('ActivatedPlugin', null, '2026-09-02 10:00:00');

        Option::set('Marketplace.PluginTrialRequest.PendingPlugin', json_encode(['requestTime' => strtotime('2026-10-05 10:00:00')]));
        Option::set('Marketplace.PluginTrialRequest.RequestedAgainPlugin', json_encode(['requestTime' => strtotime('2026-10-05 10:00:00')]));

        $this->runUpdate();
        $this->runUpdate();

        $columns = array_column(Db::fetchAll('SHOW COLUMNS FROM ' . Common::prefixTable('plugin_trial_request')), 'Field');
        self::assertContains('display_name', $columns);

        $decisions = Db::fetchAll(
            'SELECT iddecision, plugin_name, decision, decided_by, note, num_requests FROM ' . Common::prefixTable('plugin_request_decision')
            . ' ORDER BY plugin_name'
        );
        self::assertSame(
            [
                ['plugin_name' => 'ActivatedPlugin', 'decision' => 'approved', 'decided_by' => null, 'note' => null, 'num_requests' => 2],
                ['plugin_name' => 'RequestedAgainPlugin', 'decision' => 'approved', 'decided_by' => null, 'note' => null, 'num_requests' => 1],
            ],
            array_map(fn ($decision) => array_diff_key(array_replace($decision, ['num_requests' => (int) $decision['num_requests']]), ['iddecision' => 1]), $decisions)
        );

        $decisionIds = array_map('intval', array_column($decisions, 'iddecision', 'plugin_name'));
        self::assertSame(
            [
                ['ActivatedPlugin', null, 'trial', null, $decisionIds['ActivatedPlugin']],
                ['ActivatedPlugin', 'alice', 'trial', null, $decisionIds['ActivatedPlugin']],
                ['PendingPlugin', 'alice', 'trial', null, null],
                ['PendingPlugin', 'bob', 'trial', null, null],
                ['RequestedAgainPlugin', 'alice', 'trial', null, $decisionIds['RequestedAgainPlugin']],
                ['RequestedAgainPlugin', 'bob', 'trial', null, null],
            ],
            array_map(fn ($request) => [
                $request['plugin_name'],
                $request['login'],
                $request['request_type'],
                $request['message'],
                $request['iddecision'] === null ? null : (int) $request['iddecision'],
            ], Db::fetchAll(
                'SELECT plugin_name, login, request_type, message, iddecision FROM ' . Common::prefixTable('plugin_trial_request')
                . ' ORDER BY plugin_name, login'
            ))
        );
    }

    public function testARerunAfterTheApprovalWasRecordedButNotLinkedRecordsItOnce(): void
    {
        $this->addRequest('ActivatedPlugin', 'alice', '2026-09-01 10:00:00');
        $this->addRequest('ActivatedPlugin', 'bob', '2026-09-02 10:00:00');

        $this->runUpdate();
        // as if the update stopped after the INSERT, before the UPDATE linked the requests to the decision
        Db::query('UPDATE ' . Common::prefixTable('plugin_trial_request') . ' SET iddecision = NULL');
        $this->runUpdate();

        $decisionIds = array_column(Db::fetchAll('SELECT iddecision FROM ' . Common::prefixTable('plugin_request_decision')), 'iddecision');
        self::assertCount(1, $decisionIds);
        self::assertSame(
            [(int) $decisionIds[0], (int) $decisionIds[0]],
            array_map('intval', array_column(Db::fetchAll('SELECT iddecision FROM ' . Common::prefixTable('plugin_trial_request')), 'iddecision'))
        );
    }

    /**
     * @dataProvider getBaselinesBeforeTheUpdate
     */
    public function testRequestersAreToldOnlyOfDecisionsAfterTheApprovalsItRecorded(?string $storedBaseline): void
    {
        $this->addRequest('ActivatedPlugin', 'alice', '2026-09-01 10:00:00');
        $baselineOption = (new \ReflectionClassConstant(DecisionNotifications::class, 'BASELINE_OPTION_NAME'))->getValue();

        if ($storedBaseline === null) {
            Option::delete($baselineOption);
        } else {
            Option::set($baselineOption, $storedBaseline);
        }

        $this->runUpdate();

        $approvalId = (int) Db::fetchOne('SELECT MAX(iddecision) FROM ' . Common::prefixTable('plugin_request_decision'));
        self::assertGreaterThan(0, $approvalId);
        Option::clearCachedOption($baselineOption);
        self::assertSame((string) $approvalId, Option::get($baselineOption));

        // decisions page views record before the baseline is, a super user's and a plugin activation's: the re-run
        // stands in for that interleaving
        Db::query(
            'INSERT INTO ' . Common::prefixTable('plugin_request_decision')
            . " (plugin_name, decision, decided_by, num_requests, ts_decided) VALUES"
            . " ('OtherPlugin', 'declined', 'superadmin', 1, ?),"
            . " ('ActivatedLaterPlugin', 'approved', NULL, 1, ?)",
            array_fill(0, 2, Date::now()->addDay(1)->getDatetime())
        );
        $this->runUpdate();

        Option::clearCachedOption($baselineOption);
        self::assertSame((string) $approvalId, Option::get($baselineOption));
    }

    public function testARerunAfterTheApprovalWasRecordedButNotTheBaselineStillCoversIt(): void
    {
        $this->addRequest('ActivatedPlugin', 'alice', '2026-09-01 10:00:00');
        $baselineOption = (new \ReflectionClassConstant(DecisionNotifications::class, 'BASELINE_OPTION_NAME'))->getValue();

        $this->runUpdate();
        $approvalId = (int) Db::fetchOne('SELECT MAX(iddecision) FROM ' . Common::prefixTable('plugin_request_decision'));
        // as if the update stopped before the baseline was raised, and was re-run later
        Db::query('UPDATE ' . Common::prefixTable('plugin_request_decision') . " SET ts_decided = '2026-09-03 10:00:00'");
        Option::set($baselineOption, '0');
        $this->runUpdate();

        Option::clearCachedOption($baselineOption);
        self::assertSame((string) $approvalId, Option::get($baselineOption));
    }

    public function getBaselinesBeforeTheUpdate(): iterable
    {
        yield 'none stored yet' => [null];
        // as a page view while the update ran would have stored it, before the approvals
        yield 'stored during the update' => ['0'];
    }

    public function testADecisionMadeAfterOnlyTheFirstStepRanIsSkipped(): void
    {
        $this->addRequest('PremiumPlugin', 'alice', '2026-11-01 00:00:00');
        $update = new Updates_6_1_0_rc2(StaticContainer::get(MigrationFactory::class));
        $update->getMigrations(new Updater())[0]->exec();

        self::assertNull(
            (new RequestHistory())->addDecision('PremiumPlugin', RequestHistory::DECISION_DECLINED, null, null, time())
        );
    }

    private function addRequest(string $pluginName, ?string $login, string $requestedAt): void
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('plugin_trial_request') . ' (plugin_name, login, ts_requested) VALUES (?, ?, ?)',
            [$pluginName, $login, $requestedAt]
        );
    }

    private function runUpdate(): void
    {
        $update = new Updates_6_1_0_rc2(StaticContainer::get(MigrationFactory::class));
        $update->doUpdate(new Updater());
    }
}
