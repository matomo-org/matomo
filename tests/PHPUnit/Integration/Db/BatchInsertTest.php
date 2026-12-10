<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Db;

use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Db\BatchInsert;
use Piwik\Filesystem;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

class BatchInsertTest extends IntegrationTestCase
{
    public function testTableInsertBatchSql()
    {
        $access = Common::prefixTable('access');
        $fields = array('login', 'idsite', 'access', 'idaccess');

        $insertValues = array(
            array('foo', '1', 'view', 1),
            array('foo', '1', 'view', 2), // duplicate
            array('foo', '2', 'view', 3),
            array('bar', '1', 'write', 4),
            array('foo', '2', 'admin', 5),
            array('baz', '1', 'view', 6),
        );
        BatchInsert::tableInsertBatchSql($access, $fields, $insertValues);

        $all = Db::fetchAll('SELECT * FROM ' . $access);
        $this->assertEquals(array(
            array(
                'idaccess' => '1',
                'login' => 'foo',
                'idsite' => '1',
                'access' => 'view',
            ),
            array(
                'idaccess' => '2',
                'login' => 'foo',
                'idsite' => '1',
                'access' => 'view',
            ),
            array(
                'idaccess' => '3',
                'login' => 'foo',
                'idsite' => '2',
                'access' => 'view',
            ),
            array(
                'idaccess' => '4',
                'login' => 'bar',
                'idsite' => '1',
                'access' => 'write',
            ),
            array(
                'idaccess' => '5',
                'login' => 'foo',
                'idsite' => '2',
                'access' => 'admin',
            ),
            5 =>
                array(
                    'idaccess' => '6',
                    'login' => 'baz',
                    'idsite' => '1',
                    'access' => 'view',
                ),
        ), $all);
    }

    public function testCreateTableFromCSVFileLoadsAFileOutsideTheLocalDirectoryWithLocal(): void
    {
        if (!Db::fetchOne('SELECT @@local_infile')) {
            $this->markTestSkipped('needs local_infile enabled on the database server');
        }

        /** @var string $tmpPath */
        $tmpPath = StaticContainer::get('path.tmp');
        $directory = $tmpPath . '/batchinserttest-' . Common::getRandomString(8) . '/';
        $fileName = 'batchinserttest.csv';
        Filesystem::mkdir($directory);
        file_put_contents($directory . $fileName, "1\r\n2\r\n");

        $general = Config::getInstance()->General;
        // skips the server-side attempt, so only LOAD DATA LOCAL INFILE is tried
        Config::getInstance()->General = array_merge($general, ['multi_server_environment' => 1]);

        try {
            Db::exec('CREATE TEMPORARY TABLE batchinserttest_load_data (value INT)');

            $loaded = BatchInsert::createTableFromCSVFile(
                'batchinserttest_load_data',
                ['value'],
                $directory . $fileName,
                ['delim' => "\t", 'quote' => '"', 'eol' => "\r\n"]
            );

            $this->assertTrue($loaded);
            $rows = Db::fetchAll('SELECT value FROM batchinserttest_load_data ORDER BY value');
            $this->assertEquals(['1', '2'], array_column($rows, 'value'));
            $this->assertFileDoesNotExist(BatchInsert::getLocalLoadDataDirectory() . $fileName);
        } finally {
            Config::getInstance()->General = $general;
            Filesystem::unlinkRecursive($directory, true);
        }
    }
}
