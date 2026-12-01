<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Db;

use Piwik\Piwik;
use Piwik\Tracker\Db\DbException;
use Zend_Db_Table;

class Adapter
{
    /**
     * Create adapter
     *
     * @param string $adapterName database adapter name
     * @param array $dbInfos database connection info
     * @param bool $connect
     * @return AdapterInterface
     */
    public static function factory(
        $adapterName,
        #[\SensitiveParameter]
        &$dbInfos,
        $connect = true
    ) {
        if ($connect) {
            if (isset($dbInfos['port']) && is_string($dbInfos['port']) && $dbInfos['port'][0] === '/') {
                $dbInfos['unix_socket'] = $dbInfos['port'];
                unset($dbInfos['host']);
                unset($dbInfos['port']);
            }

            // not used by Zend Framework
            unset($dbInfos['tables_prefix']);
            unset($dbInfos['adapter']);
            unset($dbInfos['schema']);
        }

        $className = self::getAdapterClassName($adapterName);

        // make sure not to pass any references otherwise they will modify $dbInfos
        $infos = array();
        foreach ($dbInfos as $key => $val) {
            $infos[$key] = $val;
        }

        $adapter = new $className($infos);

        if ($connect) {
            try {
                $adapter->getConnection();

                Zend_Db_Table::setDefaultAdapter($adapter);
                // we don't want the connection information to appear in the logs
                $adapter->resetConfig();
            } catch (\Exception $e) {
                // we don't want certain exceptions to leak information
                if (self::isAccountLimitError($e, true)) {
                    throw new \Exception(Piwik::translate('General_ExceptionDatabaseResourceLimit'));
                }

                $msg = self::overriddenExceptionMessage($e->getMessage());
                if ('' !== $msg) {
                    throw new \Exception($msg);
                }

                // the previous exception holds the arguments of the connect call in its backtrace
                if ($e instanceof \Zend_Db_Adapter_Exception && null !== $e->getPrevious()) {
                    throw new \Zend_Db_Adapter_Exception($e->getMessage(), $e->getCode());
                }

                throw $e;
            }
        }

        return $adapter;
    }

    /**
     * Get adapter class name
     *
     * @param string $adapterName
     * @return string
     * @throws \Exception
     */
    private static function getAdapterClassName($adapterName)
    {
        $className = 'Piwik\Db\Adapter\\' . str_replace(' ', '\\', ucwords(str_replace(array('_', '\\'), ' ', strtolower($adapterName))));
        if (!class_exists($className)) {
            throw new \Exception(sprintf("Adapter '%s' is not valid. Maybe check that your Matomo configuration files in config/*.ini.php are readable by the webserver.", $adapterName));
        }
        return $className;
    }

    /**
     * Get default port for named adapter
     *
     * @deprecated use Schema::getDefaultPortForSchema instead
     * @param string $adapterName
     * @return int
     */
    public static function getDefaultPortForAdapter($adapterName)
    {
        $className = self::getAdapterClassName($adapterName);
        return call_user_func(array($className, 'getDefaultPort'));
    }

    /**
     * Get list of adapters
     *
     * @return array
     */
    public static function getAdapters()
    {
        static $adapterNames = array(
            // currently supported by Piwik
            'Pdo\Mysql',
            'Mysqli',

            // other adapters supported by Zend_Db
        );

        $adapters = array();

        foreach ($adapterNames as $adapterName) {
            $className = '\Piwik\Db\Adapter\\' . $adapterName;
            if (call_user_func(array($className, 'isEnabled'))) {
                $adapters[] = strtoupper($adapterName);
            }
        }

        return $adapters;
    }

    /**
     * Checks if the available adapters are recommended by Piwik or not.
     * @param string $adapterName
     * @return bool
     */
    public static function isRecommendedAdapter($adapterName)
    {
        return strtolower($adapterName) === 'pdo/mysql';
    }

    /**
     * Returns whether the database server reported that the database account reached one of its limits.
     *
     * The messages of these errors name the database account.
     *
     * @param bool $whenConnecting Whether the exception was thrown while connecting to the database server.
     */
    public static function isAccountLimitError(\Throwable $e, bool $whenConnecting = false): bool
    {
        if (!$e instanceof \PDOException && !$e instanceof \Zend_Db_Exception && !$e instanceof DbException) {
            return false;
        }

        // 1203: too many connections of the account, 1226: another limit of the account
        $limitErrors = [1203, 1226];

        // PDO puts the error number right after the SQLSTATE, the tracker adds prefixes like "Error query: "
        if (preg_match('/^(?:[A-Za-z ]+: )*SQLSTATE\[\w+\](?: \[|: [^:]+: )(\d+)/', $e->getMessage(), $matches)) {
            return in_array((int) $matches[1], $limitErrors, true);
        }

        // other messages can contain numbers of the query, so only the code counts
        if (in_array($e->getCode(), $limitErrors, true)) {
            return true;
        }

        // a failed mysqli connection reports the number only here, and keeps it until the next connection attempt
        return $whenConnecting
            && function_exists('mysqli_connect_errno')
            && in_array(mysqli_connect_errno(), $limitErrors, true);
    }

    /**
     * Intercepts certain exception messages and replaces leaky ones with ones that don't reveal too much info
     * @param string $message
     * @return string
     */
    public static function overriddenExceptionMessage($message)
    {
        $safeMessageMap = array(
            // add any exception search terms and their replacement message here
            '[2006]'                        => Piwik::translate('General_ExceptionDatabaseUnavailable'),
            'MySQL server has gone away'    => Piwik::translate('General_ExceptionDatabaseUnavailable'),
            '[1184]'                        => Piwik::translate('General_ExceptionDatabaseUnavailable'),
            'Aborted connection'            => Piwik::translate('General_ExceptionDatabaseUnavailable'),
            '[1698]'                        => Piwik::translate('General_ExceptionDatabaseAccess'),
            'Access denied'                 => Piwik::translate('General_ExceptionDatabaseAccess'),
        );

        foreach ($safeMessageMap as $search_term => $safeMessage) {
            if (strpos($message, $search_term) !== false) {
                return $safeMessage;
            }
        }

        return '';
    }
}
