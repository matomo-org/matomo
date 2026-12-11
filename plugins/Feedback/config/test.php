<?php

use Piwik\Plugins\Feedback\Survey\RefreshScheduler;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InactiveRefreshScheduler;

return [
    // tests answer it from fixtures through the Http.sendHttpRequest event, see tests/Integration/Survey
    'Feedback.surveyCampaignsUrl' => 'http://local.plugins.matomo.org/api/2.0/survey-campaigns',
    RefreshScheduler::class => Piwik\DI::autowire(InactiveRefreshScheduler::class),
];
