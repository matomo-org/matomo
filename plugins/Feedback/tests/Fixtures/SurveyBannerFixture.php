<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Fixtures;

use Piwik\Date;
use Piwik\DbHelper;
use Piwik\DI;
use Piwik\Piwik;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Tests\Framework\Fixture;

/**
 * One website, the anonymous user, and a feedback question that is due for whoever opens a reporting page, so that
 * the UI tests can log in as a new user on every run and still see what the survey banner hides.
 */
class SurveyBannerFixture extends Fixture
{
    public function setUp(): void
    {
        parent::setUp();

        if (!self::siteCreated(1)) {
            self::createWebsite('2019-01-01 00:00:00');
        }

        DbHelper::createAnonymousUser();
    }

    public function provideContainerConfig()
    {
        return [
            'observers.global' => DI::add([
                [
                    'Request.dispatch',
                    DI::value(function ($module, $action) {
                        if ('CoreHome' !== $module || Piwik::isUserIsAnonymous()) {
                            return;
                        }

                        $settings = new UserScopedSettingsAccessManager();
                        $login = Piwik::getCurrentUserLogin();
                        if (false === $settings->get('Feedback', $login, 'nextFeedbackReminder', false)) {
                            $settings->set('Feedback', $login, 'nextFeedbackReminder', Date::yesterday()->toString('Y-m-d'));
                        }
                    }),
                ],
            ]),
        ];
    }
}
