<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Db\Adapter;

use Exception;
use Piwik\Config;
use Piwik\Db;
use Piwik\Db\AdapterInterface;
use Piwik\Db\BatchInsert;
use Piwik\Db\Schema;
use Piwik\Filesystem;
use Piwik\Piwik;
use Zend_Config;
use Zend_Db_Adapter_Mysqli;
use Zend_Db_Adapter_Mysqli_Exception;

class Mysqli extends Zend_Db_Adapter_Mysqli implements AdapterInterface
{
    use Db\TransactionalDatabaseDynamicTrait;

    /**
     * @param array|Zend_Config $config database configuration
     */
    public function __construct($config)
    {
        // Allow LOAD DATA LOCAL INFILE only for files in Matomo's tmp/assets/ directory (unless php.ini enables mysqli.allow_local_infile)
        if (defined('MYSQLI_OPT_LOAD_DATA_LOCAL_DIR')) {
            $localLoadDataDirectory = BatchInsert::getLocalLoadDataDirectory();
            if (!is_dir($localLoadDataDirectory)) {
                Filesystem::mkdir($localLoadDataDirectory);
            }
            if (is_dir($localLoadDataDirectory)) {
                $config['driver_options'][MYSQLI_OPT_LOAD_DATA_LOCAL_DIR] = $localLoadDataDirectory;
            }
        }

        if ($config['enable_ssl']) {
            if (!empty($config['ssl_key'])) {
                $config['driver_options']['ssl_key'] = $config['ssl_key'];
            }
            if (!empty($config['ssl_cert'])) {
                $config['driver_options']['ssl_cert'] = $config['ssl_cert'];
            }
            if (!empty($config['ssl_ca'])) {
                $config['driver_options']['ssl_ca'] = $config['ssl_ca'];
            }
            if (!empty($config['ssl_ca_path'])) {
                $config['driver_options']['ssl_ca_path'] = $config['ssl_ca_path'];
            }
            if (!empty($config['ssl_cipher'])) {
                $config['driver_options']['ssl_cipher'] = $config['ssl_cipher'];
            }
            if (!empty($config['ssl_no_verify'])) {
                $config['driver_options']['ssl_no_verify'] = $config['ssl_no_verify'];
            }
        }

        parent::__construct($config);
    }

    /**
     * Reset the configuration variables in this adapter.
     */
    public function resetConfig()
    {
        $this->_config = array();
    }

    protected function _connect() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
    {
        if ($this->_connection) {
            return;
        }

        // The default error reporting of mysqli changed in PHP 8.1. To circumvent problems in our error handling we set
        // the erroring reporting to the default that was used prior PHP 8.1
        // See https://php.watch/versions/8.1/mysqli-error-mode for more details
        mysqli_report(MYSQLI_REPORT_OFF);

        parent::_connect();

        $this->_connection->query('SET sql_mode = "' . Db::SQL_MODE . '"');
    }

    /**
     * Checks the database server version against the required minimum for the
     * detected server type (MySQL or MariaDB).
     *
     * @throws Exception
     */
    public function checkServerVersion()
    {
        $serverVersion     = (string) $this->getServerVersion();
        $requiredVersion   = Schema::getMinimumSupportedVersionForServer($serverVersion);
        $comparableVersion = Schema::getComparableVersion($serverVersion);
        $databaseType      = Schema::getServerTypeFromVersion($serverVersion);

        if (version_compare($comparableVersion, $requiredVersion) === -1) {
            throw new Exception(Piwik::translate('General_ExceptionDatabaseVersion', array($databaseType, $comparableVersion, $requiredVersion)));
        }
    }

    /**
     * Returns the raw database server version
     *
     * @return null|string
     */
    public function getServerVersion()
    {
        // prioritizing SELECT @@VERSION in case the connection version string is incorrect (which can
        // occur on Azure)
        $versionInfo = $this->fetchAll('SELECT @@VERSION');

        if (count($versionInfo)) {
            return $versionInfo[0]['@@VERSION'];
        }

        return parent::getServerVersion();
    }

    /**
     * Return number of affected rows in last query
     *
     * @param mixed $queryResult Result from query()
     * @return int
     */
    public function rowCount($queryResult)
    {
        if ($queryResult instanceof \Zend_Db_Statement_Mysqli) {
            return $queryResult->rowCount();
        }

        return mysqli_affected_rows($this->_connection);
    }

    /**
     * Returns true if this adapter's required extensions are enabled
     *
     * @return bool
     */
    public static function isEnabled()
    {
        $extensions = @get_loaded_extensions();
        return in_array('mysqli', $extensions);
    }

    /**
     * Returns true if this adapter supports blobs as fields
     *
     * @return bool
     */
    public function hasBlobDataType()
    {
        return true;
    }

    /**
     * Returns true if this adapter supports bulk loading
     *
     * @return bool
     */
    public function hasBulkLoader()
    {
        return true;
    }

    /**
     * Test error number
     *
     * @param Exception $e
     * @param string|int $errno
     * @return bool
     */
    public function isErrNo($e, $errno)
    {
        return self::isMysqliErrorNumber($e, $this->_connection, $errno);
    }

    /**
     * Test error number
     *
     * @param Exception $e
     * @param \mysqli|null $connection
     * @param string|int $errno
     * @return bool
     */
    public static function isMysqliErrorNumber($e, $connection, $errno)
    {
        if (is_null($connection)) {
            if (preg_match('/(?:\[|\s)([0-9]{4})(?:\]|\s)/', $e->getMessage(), $match)) {
                return $match[1] == $errno;
            }
            return mysqli_connect_errno() == $errno;
        }

        // the connection only keeps the error of its latest statement, so prefer the number the exception carries
        if (is_int($e->getCode()) && $e->getCode() > 0) {
            return $e->getCode() == $errno;
        }

        return mysqli_errno($connection) == $errno;
    }

    /**
     * Execute unprepared SQL query and throw away the result
     *
     * Workaround some SQL statements not compatible with prepare().
     * See https://framework.zend.com/issues/browse/ZF-1398
     *
     * @param string $sqlQuery
     * @return int  Number of rows affected (SELECT/INSERT/UPDATE/DELETE)
     * @throws Zend_Db_Adapter_Mysqli_Exception If the query fails
     */
    public function exec($sqlQuery)
    {
        $rc = mysqli_query($this->_connection, $sqlQuery);
        if ($rc === false) {
            // error reporting is off, see _connect(), so mysqli does not throw an exception itself
            $errno = mysqli_errno($this->_connection);
            throw new Zend_Db_Adapter_Mysqli_Exception(
                sprintf('Mysqli query error: %d %s', $errno, mysqli_error($this->_connection)),
                $errno
            );
        }

        $rowsAffected = mysqli_affected_rows($this->_connection);
        if (!is_bool($rc)) {
            mysqli_free_result($rc);
        }
        return $rowsAffected;
    }


    /**
     * Get client version
     *
     * @return string
     */
    public function getClientVersion()
    {
        $this->_connect();

        $version  = $this->_connection->server_version;
        $major    = (int)($version / 10000);
        $minor    = (int)($version % 10000 / 100);
        $revision = (int)($version % 100);

        return $major . '.' . $minor . '.' . $revision;
    }
}
