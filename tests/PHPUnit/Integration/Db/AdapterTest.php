<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Db;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Db\Adapter;
use Piwik\Db\BatchInsert;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Db\DbException;

/**
 * @group Core
 * @group Db
 */
class AdapterTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
    }

    public function tearDown(): void
    {
        Fixture::resetTranslations();

        parent::tearDown();
    }

    /**
     * @dataProvider getExceptionMessages
     */
    public function testOverriddenExceptionMessage(string $message, string $expected): void
    {
        $this->assertSame($expected, Adapter::overriddenExceptionMessage($message));
    }

    public function getExceptionMessages(): iterable
    {
        yield 'access denied' => [
            "SQLSTATE[HY000] [1045] Access denied for user 'some'@'localhost' (using password: YES)",
            'Database access denied',
        ];
        yield 'server has gone away' => ['SQLSTATE[HY000] [2006] MySQL server has gone away', 'MySQL server has gone away'];
        yield 'aborted connection' => [
            "SQLSTATE[08S01] [1184] Aborted connection 5 to db: 'some' user: 'some' host: 'localhost' (init_connect command failed)",
            'MySQL server has gone away',
        ];
        yield 'not overridden' => ["SQLSTATE[HY000] [1049] Unknown database 'some'", ''];
    }

    public function testFactoryDropsThePreviousExceptionOfAFailedConnection(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('needs the pdo_mysql extension');
        }

        // nothing listens on this port
        $dbInfos = [
            'host' => '127.0.0.1',
            'port' => 1,
            'username' => 'some',
            'password' => 'secret',
            'dbname' => 'some',
            'enable_ssl' => false,
        ];

        try {
            Adapter::factory('PDO\\MYSQL', $dbInfos);
            $this->fail('The connection should have failed');
        } catch (\Zend_Db_Adapter_Exception $e) {
            $this->assertStringContainsString('[2002]', $e->getMessage());
            $this->assertSame(2002, $e->getCode());
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @dataProvider getAdapterNames
     */
    public function testLoadDataLocalInfileOnlyReadsFilesFromTheLoadDataDirectory(string $adapterName, string $extension): void
    {
        if (!extension_loaded($extension)) {
            $this->markTestSkipped('needs the ' . $extension . ' extension');
        }

        if ($extension === 'mysqli' && ini_get('mysqli.allow_local_infile')) {
            $this->markTestSkipped('mysqli.allow_local_infile lets mysqli load files from any directory');
        }

        $dbInfos = Db::getDatabaseConfig();
        /** @var Adapter\Pdo\Mysql|Adapter\Mysqli $db */
        $db = Adapter::factory($adapterName, $dbInfos);

        if (!$db->fetchOne('SELECT @@local_infile')) {
            $this->markTestSkipped('needs local_infile enabled on the database server');
        }

        $insideFile = BatchInsert::getLocalLoadDataDirectory() . 'adaptertest-' . Common::getRandomString(8) . '.csv';
        /** @var string $tmpPath */
        $tmpPath = StaticContainer::get('path.tmp');
        $outsideFile = $tmpPath . '/adaptertest-' . Common::getRandomString(8) . '.csv';
        file_put_contents($insideFile, "1\n");
        file_put_contents($outsideFile, "2\n");

        try {
            $db->exec('CREATE TEMPORARY TABLE adaptertest_load_data (value INT)');
            $this->assertSame(1, (int) $db->exec("LOAD DATA LOCAL INFILE '$insideFile' INTO TABLE adaptertest_load_data"));

            try {
                // the mysqli adapter reports a failed statement as -1 affected rows instead of throwing
                $this->assertLessThan(1, (int) $db->exec("LOAD DATA LOCAL INFILE '$outsideFile' INTO TABLE adaptertest_load_data"));
            } catch (\Zend_Db_Exception | \PDOException $e) {
                $this->assertStringContainsString('2068', $e->getMessage());
            }

            $this->assertSame(['1'], array_map('strval', $db->fetchCol('SELECT value FROM adaptertest_load_data')));
        } finally {
            @unlink($insideFile);
            @unlink($outsideFile);
            $db->closeConnection();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public function getAdapterNames(): iterable
    {
        yield 'PDO' => ['PDO\\MYSQL', 'pdo_mysql'];
        yield 'mysqli' => ['MYSQLI', 'mysqli'];
    }

    /**
     * @dataProvider getAccountLimitErrors
     */
    public function testIsAccountLimitError(\Throwable $exception, bool $expected): void
    {
        $this->assertSame($expected, Adapter::isAccountLimitError($exception));
    }

    public function testIsAccountLimitErrorIgnoresTheConnectionErrorUnlessConnecting(): void
    {
        $exception = new \Zend_Db_Adapter_Mysqli_Exception('Unknown database');

        $this->assertFalse(Adapter::isAccountLimitError($exception));
        // no connection attempt failed with a limit error in this process
        $this->assertFalse(Adapter::isAccountLimitError($exception, true));
    }

    public function getAccountLimitErrors(): iterable
    {
        $tooManyConnections = "SQLSTATE[HY000] [1203] User some already has more than 'max_user_connections' active connections";
        $limitWhenConnecting = "SQLSTATE[HY000] [1226] User 'some' has exceeded the 'max_connections_per_hour' resource (current value: 5)";
        $limitWhenQuerying = "SQLSTATE[42000]: Syntax error or access violation: 1226 User 'some' has exceeded the 'max_questions' resource (current value: 5)";

        yield 'too many connections' => [new \PDOException($tooManyConnections), true];
        yield 'limit when connecting' => [new \Zend_Db_Adapter_Exception($limitWhenConnecting, 1226), true];
        yield 'limit when querying' => [new \Zend_Db_Statement_Exception($limitWhenQuerying, 42000), true];
        yield 'limit with the number as code only' => [
            new \Zend_Db_Statement_Mysqli_Exception("Mysqli statement execute error : User 'some' has exceeded the 'max_updates' resource", 1226),
            true,
        ];
        yield 'limit in the tracker' => [
            new DbException('Error query: Error query: ' . $limitWhenQuerying . ' In query: SELECT 1 Parameters: array ()', 42000),
            true,
        ];
        yield 'number of a limit in the query of a tracker PDO error' => [
            new DbException("Error query: SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x' In query: SELECT x FROM t WHERE idsite = 1226 AND y Parameters: array ()", 42),
            false,
        ];
        yield 'number of a limit in the query of a tracker PDO error without a number' => [
            new DbException('Error query: SQLSTATE[HY093]: Invalid parameter number: number of bound variables does not match number of tokens In query: SELECT x FROM t WHERE idsite = 1226 AND y Parameters: array ()'),
            false,
        ];
        yield 'number of a limit in the query of another error' => [
            new \Zend_Db_Statement_Mysqli_Exception("Mysqli prepare error: You have an error in your SQL syntax near 'WHERE idsite = 1226 AND' at line 1", 1064),
            false,
        ];
        yield 'number of a limit in the query of a tracker error' => [
            new DbException("Error query: Unknown column 'x' In query: SELECT x FROM t WHERE idsite = 1203 AND y"),
            false,
        ];
        yield 'another database error' => [new \PDOException("SQLSTATE[HY000] [1049] Unknown database 'some'"), false];
        yield 'not a database error' => [new \Exception($limitWhenQuerying, 1226), false];
    }
}
