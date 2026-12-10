<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Updates;

use Piwik\Common;
use Piwik\Date;
use Piwik\Option;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates;

/**
 * Lets a plugin request be for an install as well as a trial, carry a note, and end with a superuser's decision.
 */
class Updates_6_1_0_rc2 extends Updates
{
    private MigrationFactory $migration;

    public function __construct(MigrationFactory $factory)
    {
        $this->migration = $factory;
    }

    /**
     * @return Migration[]
     */
    public function getMigrations(Updater $updater)
    {
        $decidedAt = Date::now()->getDatetime();

        return array_merge(
            [
                // created first, so a decision made before the columns exist finds them missing rather than the table
                $this->migration->db->createTable('plugin_request_decision', [
                    'iddecision' => 'INTEGER UNSIGNED NOT NULL AUTO_INCREMENT',
                    'plugin_name' => 'VARCHAR(60) NOT NULL',
                    'decision' => 'VARCHAR(10) NOT NULL',
                    'decided_by' => 'VARCHAR(100) NULL',
                    'note' => 'TEXT NULL',
                    'num_requests' => 'INTEGER UNSIGNED NOT NULL',
                    'ts_decided' => 'DATETIME NOT NULL',
                ], ['iddecision']),
                $this->migration->db->addIndex('plugin_request_decision', ['ts_decided'], 'index_ts_decided'),
                // the defaults make every request stored so far a pending trial request without a note
                $this->migration->db->addColumns('plugin_trial_request', [
                    'request_type' => "VARCHAR(10) NOT NULL DEFAULT 'trial'",
                    'message' => 'TEXT NULL',
                    'iddecision' => 'INTEGER UNSIGNED NULL',
                    'display_name' => 'VARCHAR(255) NULL',
                ]),
                $this->migration->db->addIndex('plugin_trial_request', ['iddecision', 'plugin_name'], 'index_iddecision_plugin_name'),
            ],
            $this->getFulfilledRequestMigrations($decidedAt),
            $this->getDecisionNoticeBaselineMigrations($decidedAt)
        );
    }

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }

    /**
     * Until now a request ended only when its plugin was activated, which cleared the pending option and left the
     * plugin's rows in the history. Those requests are recorded as approved automatically, as activating a plugin now
     * does, so they are not shown as pending. A plugin requested again since keeps the requests made from the time its
     * pending option was stored.
     *
     * @return Migration[]
     */
    private function getFulfilledRequestMigrations(string $decidedAt): array
    {
        $optionPrefix = 'Marketplace.PluginTrialRequest.';
        $pendingSince = [];

        foreach (Option::getLike($optionPrefix . '%') as $optionName => $value) {
            $requestTime = (int) (json_decode($value, true)['requestTime'] ?? 0);
            if ($requestTime >= Date::FIRST_WEBSITE_TIMESTAMP) {
                $pendingSince[substr($optionName, strlen($optionPrefix))] = Date::factory($requestTime)->getDatetime();
            }
        }

        $migrations = $this->getAutomaticApprovalMigrations(
            empty($pendingSince) ? '1 = 1' : 'r.plugin_name NOT IN (' . Common::getSqlStringFieldsArray($pendingSince) . ')',
            array_keys($pendingSince),
            $decidedAt
        );

        foreach ($pendingSince as $pluginName => $requestedAt) {
            $migrations = array_merge($migrations, $this->getAutomaticApprovalMigrations(
                'r.plugin_name = ? AND r.ts_requested < ?',
                [$pluginName, $requestedAt],
                $decidedAt
            ));
        }

        return $migrations;
    }

    /**
     * Requesters are told of decisions in Matomo only from the newest one recorded here, so the approvals above are not
     * announced. Read by the Marketplace's DecisionNotifications. A baseline a page view stored while the update ran is
     * raised past the approvals; the value is text, so it is compared as a number. Decisions are announced by ID, so one
     * recorded by a page view while the update runs may not be announced either: an automatic approval stamped no later
     * than the update's own timestamp, which counts whole seconds, is not above the baseline, and nor is any decision recorded
     * before the update's last approval. A re-run covers the approvals an interrupted run recorded, and with them any
     * automatic approval made between the two runs, which is then not announced either.
     *
     * @return Migration[]
     */
    private function getDecisionNoticeBaselineMigrations(string $decidedAt): array
    {
        $optionTable = Common::prefixTable('option');
        $decisionTable = Common::prefixTable('plugin_request_decision');
        $optionName = 'Marketplace.PluginRequestDecisionsBaseline';

        return [
            $this->migration->db->boundSql(
                "INSERT IGNORE INTO `$optionTable` (option_name, option_value, autoload) VALUES (?, '0', 0)",
                [$optionName]
            ),
            $this->migration->db->boundSql(
                "UPDATE `$optionTable`
                 SET option_value = GREATEST(CAST(option_value AS UNSIGNED), (SELECT COALESCE(MAX(iddecision), 0) FROM `$decisionTable` WHERE decided_by IS NULL AND ts_decided <= ?))
                 WHERE option_name = ?",
                [$decidedAt, $optionName]
            ),
        ];
    }

    /**
     * Only undecided requests made before the update are matched, so a request made while it runs stays pending. A
     * re-run records no decision twice: after both statements succeeded no request is undecided, and after only the
     * INSERT succeeded its decision is newer than the requests, which the UPDATE then links to it.
     *
     * @param list<string> $bind for $condition
     * @return Migration[]
     */
    private function getAutomaticApprovalMigrations(string $condition, array $bind, string $decidedAt): array
    {
        $requestTable = Common::prefixTable('plugin_trial_request');
        $decisionTable = Common::prefixTable('plugin_request_decision');

        return [
            $this->migration->db->boundSql(
                "INSERT INTO `$decisionTable` (plugin_name, decision, decided_by, note, num_requests, ts_decided)
                 SELECT r.plugin_name, 'approved', NULL, NULL, COUNT(*), ?
                 FROM `$requestTable` r
                 WHERE r.iddecision IS NULL AND r.ts_requested <= ? AND $condition
                   AND NOT EXISTS (
                       SELECT 1 FROM `$decisionTable` d WHERE d.plugin_name = r.plugin_name AND d.ts_decided >= r.ts_requested
                   )
                 GROUP BY r.plugin_name",
                array_merge([$decidedAt, $decidedAt], $bind)
            ),
            $this->migration->db->boundSql(
                "UPDATE `$requestTable` r
                 SET r.iddecision = (SELECT MAX(d.iddecision) FROM `$decisionTable` d WHERE d.plugin_name = r.plugin_name)
                 WHERE r.iddecision IS NULL AND r.ts_requested <= ? AND $condition",
                array_merge([$decidedAt], $bind)
            ),
        ];
    }
}
