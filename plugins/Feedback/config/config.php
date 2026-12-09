<?php

use Piwik\Plugins\Feedback\Survey\CampaignRefresher;

return [
    // a plain GET of this URL, the same on every installation. Point it to a local Marketplace for development.
    'Feedback.surveyCampaignsUrl' => 'https://plugins.matomo.org/api/2.0/survey-campaigns',
    CampaignRefresher::class => Piwik\DI::autowire()
        ->constructorParameter('url', Piwik\DI::get('Feedback.surveyCampaignsUrl')),
    'popularHelpTopics' => [
        ['title' => 'Feedback_NotTrackingVisits', 'url' => 'https://matomo.org/faq/troubleshooting/faq_58/'],
        ['title' => 'Feedback_TrackMultipleSites', 'url' => 'https://matomo.org/faq/troubleshooting/faq_104/'],
        ['title' => 'Feedback_HowToMigrateFromGA', 'url' => 'https://matomo.org/faq/how-to/faq_102/'],
        ['title' => 'Feedback_HowToDefineAndTrackGoals', 'url' => 'https://matomo.org/docs/tracking-goals-web-analytics/'],
        ['title' => 'Feedback_HowToGetStartedWithMtm', 'url' => 'https://matomo.org/guide/tag-manager/getting-started-with-tag-manager/'],
        ['title' => 'Feedback_HowToMigrateFromGtm', 'url' => 'https://matomo.org/faq/tag-manager/migrating-from-google-tag-manager/'],
        ['title' => 'Feedback_HowToTrackEcommerce', 'url' => 'https://matomo.org/docs/ecommerce-analytics/'],
    ],
];
