<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\BulkTracking\Tracker;

use Exception;
use Piwik\Common;
use Piwik\Exception\InvalidRequestParameterException;
use Piwik\NoAccessException;
use Piwik\Tracker\Request;
use Piwik\Tracker\TrackerConfig;

class Requests
{
    public function requiresAuthentication()
    {
        $requiresAuth = TrackerConfig::getConfigValue('bulk_requests_require_authentication');

        return !empty($requiresAuth);
    }

    /**
     * @param Request[] $requests
     * @throws Exception
     */
    public function authenticateRequests($requests)
    {
        foreach ($requests as $request) {
            $this->checkTokenAuthNotEmpty($request->getTokenAuth());

            if (!$request->isAuthenticated()) {
                $msg = sprintf("token_auth specified does not have Admin permission for idsite=%s", $request->getIdSite());
                throw new NoAccessException($msg, 403);
            }
        }
    }

    private function checkTokenAuthNotEmpty($token)
    {
        if (empty($token)) {
            throw new NoAccessException("token_auth must be specified when using Bulk Tracking Import. "
                . " See <a href='https://developer.matomo.org/api-reference/tracking-api'>Tracking Doc</a>");
        }
    }

    /**
     * @return string|false
     */
    public function getRawBulkRequest()
    {
        return file_get_contents("php://input");
    }

    public function isUsingBulkRequest($rawData)
    {
        if (!empty($rawData)) {
            return strpos($rawData, '"requests"') || strpos($rawData, "'requests'");
        }

        return false;
    }

    public function getRequestsArrayFromBulkRequest($rawData)
    {
        return $this->getRequestsAndTokenAuth($this->decodeBulkRequest($rawData));
    }

    private function decodeBulkRequest($rawData): mixed
    {
        $rawData = trim($rawData);
        $rawData = Common::sanitizeLineBreaks($rawData);

        // POST data can be array of string URLs or array of arrays w/ visit info
        return json_decode($rawData, $assoc = true);
    }

    private function getRequestsAndTokenAuth(mixed $jsonData): array
    {
        $tokenAuth = Common::getRequestVar('token_auth', false, 'string', $jsonData);

        $requests = array();
        if (isset($jsonData['requests'])) {
            $requests = $jsonData['requests'];
        }

        return array($requests, $tokenAuth);
    }

    public function shouldSendResponse($rawData): bool
    {
        $jsonData = $this->decodeBulkRequest($rawData);

        return !!Common::getRequestVar('send_image', true, 'string', $jsonData);
    }

    public function initRequestsAndTokenAuth($rawData)
    {
        $jsonData = $this->decodeBulkRequest($rawData);

        if (!is_array($jsonData) || !is_array($jsonData['requests'] ?? null)) {
            throw new InvalidRequestParameterException("The bulk tracking request body must be a JSON object with a 'requests' array.");
        }

        list($requests, $tokenAuth) = $this->getRequestsAndTokenAuth($jsonData);

        $validRequests = array();
        $requestTokenAuth = empty($tokenAuth) ? null : $tokenAuth;

        if (!empty($requests)) {
            foreach ($requests as $index => $request) {
                // if a string is sent, we assume its a URL and try to parse it
                if (is_string($request)) {
                    $params = array();

                    $url = @parse_url($request);
                    if (!empty($url['query'])) {
                        @parse_str($url['query'], $params);
                        $validRequests[] = new Request($params, $requestTokenAuth);
                    }
                } else {
                    $validRequests[] = new Request($request, $requestTokenAuth);
                }
            }
        }

        return array($validRequests, $tokenAuth);
    }
}
