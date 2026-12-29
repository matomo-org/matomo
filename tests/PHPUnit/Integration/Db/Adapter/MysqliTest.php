<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Db\Adapter;

use Piwik\Common;
use Piwik\Config;
use Piwik\Db\Adapter\Mysqli;
use Exception;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater\Migration\Db\Sql;
use Zend_Db_Adapter_Mysqli_Exception;

class MysqliTest extends IntegrationTestCase
{
    public function testIsMysqliErrorNumberWhenNoConnectionIsSet()
    {
        $e = new Exception('Error query: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
        $connection = null;
        $this->assertTrue(Mysqli::isMysqliErrorNumber($e, $connection, 1062));
        $this->assertTrue(Mysqli::isMysqliErrorNumber($e, $connection, '1062'));

        $this->assertFalse(Mysqli::isMysqliErrorNumber($e, $connection, '2300'));
        $this->assertFalse(Mysqli::isMysqliErrorNumber($e, $connection, '23000'));
    }

    public function testIsMysqliErrorNumberUsesTheNumberTheExceptionCarries()
    {
        $config = Config::getInstance()->database;
        mysqli_report(MYSQLI_REPORT_OFF);
        $connection = new \mysqli($config['host'], $config['username'], $config['password'], $config['dbname'], (int) $config['port']);

        // a later statement replaces the error the connection reports
        $connection->query('SELECT 1');
        $e = new Exception('Mysqli statement execute error : Deadlock found when trying to get lock', 1213);

        $this->assertTrue(Mysqli::isMysqliErrorNumber($e, $connection, 1213));
        $this->assertFalse(Mysqli::isMysqliErrorNumber($e, $connection, 1205));
        $this->assertFalse(Mysqli::isMysqliErrorNumber(new Exception('No number'), $connection, 1213));

        $connection->close();
    }

    public function testExecThrowsAnExceptionWithTheErrorNumberWhenTheQueryFails()
    {
        $adapter = $this->getAdapter();

        try {
            $adapter->exec('ALTER TABLE `' . Common::prefixTable('option') . '` ADD COLUMN `option_name` INT');
            $this->fail('Expected an exception');
        } catch (Zend_Db_Adapter_Mysqli_Exception $e) {
            $this->assertStringContainsString('option_name', $e->getMessage());
            $this->assertTrue($adapter->isErrNo($e, Sql::ERROR_CODE_DUPLICATE_COLUMN));
        } finally {
            $adapter->closeConnection();
        }
    }

    public function testExecReturnsTheNumberOfAffectedRows()
    {
        $adapter = $this->getAdapter();
        $table = Common::prefixTable('option');

        $this->assertSame(1, $adapter->exec("INSERT INTO `$table` (option_name, option_value) VALUES ('mysqliTest', '1')"));
        $this->assertSame(0, $adapter->exec("UPDATE `$table` SET option_value = '2' WHERE option_name = 'doesNotExist'"));

        $adapter->closeConnection();
    }

    private function getAdapter(): Mysqli
    {
        $adapter = new Mysqli(Config::getInstance()->database);
        $adapter->getConnection();

        return $adapter;
    }
}
