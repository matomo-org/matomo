<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\BulkTracking\Tracker;

use Piwik\Access;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db\TransactionErrors;
use Piwik\Piwik;
use Piwik\Tracker;
use Piwik\Tracker\RequestSet;
use Piwik\Tracker\TrackerConfig;
use Exception;

class Handler extends Tracker\Handler
{
    private $transactionId = null;

    public function __construct()
    {
        parent::__construct();

        $this->setResponse(new Response());
    }

    public function onStartTrackRequests(Tracker $tracker, RequestSet $requestSet)
    {
        if ($this->isTransactionSupported($requestSet)) {
            $this->beginTransaction();
        }
    }

    public function onAllRequestsTracked(Tracker $tracker, RequestSet $requestSet)
    {
        $this->commitTransaction();

        // Do not run schedule task if we are importing logs or doing custom tracking (as it could slow down)
    }

    public function process(Tracker $tracker, RequestSet $requestSet)
    {
        $isAuthenticated = $this->isBulkTrackingRequestAuthenticated($requestSet);

        /** @var Response $response */
        $response = $this->getResponse();
        $response->setIsAuthenticated($isAuthenticated);

        $invalidRequests = array();
        foreach ($requestSet->getRequests() as $index => $request) {
            try {
                $tracker->trackRequest($request);
            } catch (Exception $e) {
                $statusCode = self::getStatusCodeForException($e);
                // eg an unknown site, an invalid parameter or a plugin's HttpCodeException with a client error
                // status; a status the client should retry fails the batch instead
                if ($statusCode < 500 && !in_array($statusCode, [408, 429], true)) {
                    Common::printDebug('Request ' . $index . ' is invalid: ' . $e->getMessage());
                    $invalidRequests[] = $index;
                } elseif (TransactionErrors::isStatementOnly(Tracker::getDatabase(), $e)) {
                    continue;
                } else {
                    throw $e;
                }
            }
        }

        $response->setInvalidRequests($invalidRequests);
    }

    public function onException(Tracker $tracker, RequestSet $requestSet, Exception $e)
    {
        try {
            $this->rollbackTransaction();
        } catch (Exception $rollbackException) {
            // the original error is the one to report
            Common::printDebug('Failed to roll back the bulk tracking transaction: ' . $rollbackException->getMessage());
        }

        parent::onException($tracker, $requestSet, $e);
    }

    private function beginTransaction()
    {
        if (empty($this->transactionId)) {
            $this->transactionId = $this->getDb()->beginTransaction();
        }
    }

    private function commitTransaction()
    {
        if (!empty($this->transactionId)) {
            try {
                $this->getDb()->commit($this->transactionId);
            } finally {
                $this->transactionId = null;
            }
        }
    }

    private function rollbackTransaction()
    {
        if (!empty($this->transactionId)) {
            $this->getDb()->rollback($this->transactionId);
            $this->transactionId = null;
        }
    }

    private function getDb()
    {
        return Tracker::getDatabase();
    }

    private function isTransactionSupported(RequestSet $requestSet): bool
    {
        if (!TrackerConfig::getBoolConfigValue('bulk_requests_use_transaction', false)) {
            return false;
        }

        // Without a token_auth the batch comes from a browser's request queue: a few hits of one
        // visitor, sent instead of single requests. A transaction would keep that visit locked
        // until the last hit is tracked, making every other request for the visit wait.
        return !empty($requestSet->getTokenAuth())
            || TrackerConfig::getBoolConfigValue('bulk_requests_without_token_auth_use_transaction', false);
    }

    private function isBulkTrackingRequestAuthenticated(RequestSet $requestSet)
    {
        $tokenAuth = $requestSet->getTokenAuth();
        if (empty($tokenAuth)) {
            return false;
        }

        Piwik::postEvent('Request.initAuthenticationObject');

        /** @var \Piwik\Auth $auth */
        $auth = StaticContainer::get('Piwik\Auth');
        $auth->setTokenAuth($tokenAuth);
        $auth->setLogin(null);
        $auth->setPassword(null);
        $auth->setPasswordHash(null);

        // Through Access rather than the result code, because reloadAccess() applies the access_level cap.
        // A fresh instance leaves the request-wide one, and each Tracker\Request's own, untouched.
        $access = new Access();

        return $access->reloadAccess($auth) && $access->hasSuperUserAccess();
    }
}
