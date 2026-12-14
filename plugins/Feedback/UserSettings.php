<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Feedback;

use Piwik\Piwik;
use Piwik\Plugins\Feedback\Survey\SurveyBanner;
use Piwik\Settings\FieldConfig;
use Piwik\Settings\Plugin\UserSetting;

class UserSettings extends \Piwik\Settings\Plugin\UserSettings
{
    public UserSetting $showSurveyInvitations;

    protected function init()
    {
        $this->title = Piwik::translate('Feedback_SurveyInvitationsSettingsTitle');

        $this->showSurveyInvitations = $this->makeSetting(
            SurveyBanner::SETTING_SHOW_INVITATIONS,
            true,
            FieldConfig::TYPE_BOOL,
            function (FieldConfig $field) {
                $field->title = Piwik::translate('Feedback_ShowSurveyInvitations');
                $field->uiControl = FieldConfig::UI_CONTROL_CHECKBOX;
                $field->inlineHelp = Piwik::translate('Feedback_ShowSurveyInvitationsHelp');
            }
        );
    }
}
