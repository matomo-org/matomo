<?php

use Piwik\DI;

return [
    // answer newsletter signups locally, so UI tests don't depend on api.matomo.org
    'observers.global' => DI::add([
        ['Http.sendHttpRequest', DI::value(function ($url, $params, &$response): void {
            if (str_contains($url, '/1.0/subscribeNewsletter/')) {
                $response = '';
            }
        })],
    ]),
];
