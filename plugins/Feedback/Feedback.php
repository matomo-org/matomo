<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback;

use Piwik\Date;
use Piwik\View;
use Piwik\Piwik;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\Feedback\Survey\MetricEvaluator;
use Piwik\Plugins\Feedback\Survey\SurveyBanner;
use Piwik\Request;
use Piwik\Plugins\Feedback\FeedbackReminder;

class Feedback extends \Piwik\Plugin
{
    public const NEVER_REMIND_ME_AGAIN = "-1";

    /**
     * @see \Piwik\Plugin::registerEvents
     */
    public function registerEvents()
    {
        return array(
            'AssetManager.getStylesheetFiles'        => 'getStylesheetFiles',
            'AssetManager.getJavaScriptFiles'        => 'getJsFiles',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'Controller.CoreHome.index.end'          => 'renderViewsAndAddToPage',
            'Feedback.surveyCampaignsRefreshed'      => 'evaluateSurveyCampaignMetrics',
            'Feedback.isSurveyBannerActive'          => 'markSurveyBannerActive',
        );
    }

    public function evaluateSurveyCampaignMetrics(): void
    {
        StaticContainer::get(MetricEvaluator::class)->evaluate();
    }

    /**
     * @param bool $isActive
     */
    public function markSurveyBannerActive(&$isActive): void
    {
        if (StaticContainer::get(SurveyBanner::class)->isActive($this->getIdSiteFromRequest())) {
            $isActive = true;
        }
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = "plugins/Feedback/stylesheets/feedback.less";
        $stylesheets[] = "plugins/Feedback/vue/src/RateFeature/RateFeature.less";
        $stylesheets[] = "plugins/Feedback/vue/src/ReviewLinks/ReviewLinks.less";
        $stylesheets[] = "plugins/Feedback/vue/src/FeedbackQuestion/FeedbackQuestion.less";
        $stylesheets[] = "plugins/Feedback/vue/src/SurveyBanner/SurveyBanner.less";
    }

    public function getJsFiles(&$jsFiles)
    {
    }

    public function getClientSideTranslationKeys(&$translationKeys)
    {
        $translationKeys[] = 'Feedback_ThankYouHeart';
        $translationKeys[] = 'Feedback_ThankYouForSpreading';
        $translationKeys[] = 'Feedback_RateFeatureTitle';
        $translationKeys[] = 'Feedback_RateFeatureThankYouTitle';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLike';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLikeNamedFeature';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLikeExtra';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLikeExtraConfigurable';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLikeExtraEasy';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageLikeExtraUseful';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislike';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeNamedFeature';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeExtra';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeExtraBugs';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeExtraMissing';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeExtraSpeed';
        $translationKeys[] = 'Feedback_RateFeatureLeaveMessageDislikeExtraEasier';
        $translationKeys[] = 'Feedback_RateFeatureOtherReason';
        $translationKeys[] = 'Feedback_SendFeedback';
        $translationKeys[] = 'Feedback_RateFeatureSendFeedbackInformation';
        $translationKeys[] = 'Feedback_RateFeatureUsefulInfo';
        $translationKeys[] = 'Feedback_RateFeatureEasyToUse';
        $translationKeys[] = 'Feedback_RateFeatureConfigurable';
        $translationKeys[] = 'Feedback_RateFeatureDislikeAddMissingFeatures';
        $translationKeys[] = 'Feedback_RateFeatureDislikeMakeEasier';
        $translationKeys[] = 'Feedback_RateFeatureDislikeSpeedUp';
        $translationKeys[] = 'Feedback_RateFeatureDislikeFixBugs';
        $translationKeys[] = 'Feedback_ReviewMatomoTitle';
        $translationKeys[] = 'Feedback_PleaseLeaveExternalReviewForMatomo';
        $translationKeys[] = 'Feedback_RemindMeLater';
        $translationKeys[] = 'Feedback_NeverAskMeAgain';
        $translationKeys[] = 'Feedback_WontShowAgain';
        $translationKeys[] = 'Feedback_AppreciateFeedback';
        $translationKeys[] = 'Feedback_Policy';
        $translationKeys[] = 'General_Ok';
        $translationKeys[] = 'General_Cancel';
        $translationKeys[] = 'Feedback_Question0';
        $translationKeys[] = 'Feedback_Question1';
        $translationKeys[] = 'Feedback_Question2';
        $translationKeys[] = 'Feedback_Question3';
        $translationKeys[] = 'Feedback_Question4';
        $translationKeys[] = 'Feedback_FeedbackTitle';
        $translationKeys[] = 'Feedback_FeedbackSubtitle';
        $translationKeys[] = 'Feedback_ThankYourForFeedback';
        $translationKeys[] = 'Feedback_ThankYou';
        $translationKeys[] = 'Feedback_MessageBodyValidationError';
        $translationKeys[] = 'Feedback_DismissSurveyInvitation';
    }

    public function renderViewsAndAddToPage(&$pageHtml)
    {
        $banners = $this->renderSurveyBanner();

        // the feedback question is only asked of superusers
        if (Piwik::hasUserSuperUserAccess()) {
            $banners .= $this->renderFeedbackQuestion();
        }

        if ('' === $banners) {
            return $pageHtml;
        }

        $matches = preg_split('/(<body.*?>)/i', $pageHtml, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);
        $pageHtml = $matches[0] . $matches[1] . $banners . $matches[2];
    }

    public function renderSurveyBanner(): string
    {
        if ($this->isDisabledInTestMode()) {
            return '';
        }

        $surveyBanner = StaticContainer::get(SurveyBanner::class);
        $campaign = $surveyBanner->getCampaignToShow($this->getIdSiteFromRequest());
        if (null === $campaign) {
            return '';
        }

        $surveyBanner->recordShown($campaign);

        $view = new View('@Feedback/surveyBanner');
        $view->surveyBanner = $surveyBanner->getBannerViewData($campaign);

        return $view->render();
    }


    public function renderFeedbackQuestion()
    {
        $feedbackQuestionBanner = new View('@Feedback/feedbackQuestionBanner');
        $feedbackQuestionBanner->showQuestionBanner = (int)$this->showQuestionBanner();

        return $feedbackQuestionBanner->render();
    }

    public function showQuestionBanner()
    {
        if (Piwik::isUserIsAnonymous()) {
            return false;
        }

        // Hide Feedback popup in all tests except if forced
        if ($this->isDisabledInTestMode()) {
            return false;
        }

        $shouldShowQuestionBanner = true;

        Piwik::postEvent('Feedback.showQuestionBanner', [&$shouldShowQuestionBanner]);

        if (!$shouldShowQuestionBanner) {
            return false;
        }

        if ($this->isSurveyBannerActive()) {
            return false;
        }

        $feedbackReminder = new FeedbackReminder();
        $nextReminderDate = $feedbackReminder->getUserOption();
        $now = Date::now()->getTimestamp();

        // If there isn't any reminder date set, or never remind me was selected previously (-1) we determine a new date
        if ($nextReminderDate === false || $nextReminderDate <= 0) {
            // if user was created within the last 6 months, we set the date to 6 months after his creation date
            $userCreatedDate = Piwik::getCurrentUserCreationDate();
            if (!empty($userCreatedDate) && Date::factory($userCreatedDate)->addMonth(6)->getTimestamp() > $now) {
                $nextReminder = Date::factory($userCreatedDate)->addMonth(6)->toString('Y-m-d');
                $feedbackReminder->setUserOption($nextReminder);
                return false;
            }

            // Otherwise we set the date to somewhen within the next 6 months
            $nextReminder = Date::now()->getStartOfDay()->addDay(Common::getRandomInt(1, 6 * 30))->toString('Y-m-d');
            $feedbackReminder->setUserOption($nextReminder);
            return false;
        }

        $nextReminderDate = Date::factory($nextReminderDate);
        if ($nextReminderDate->getTimestamp() > $now) {
            return false;
        }
        return true;
    }

    private function isSurveyBannerActive(): bool
    {
        $isSurveyBannerActive = false;

        /**
         * Asks whether a survey invitation is eligible for the current user, or was dismissed by
         * them in the last 14 days. True does not mean the invitation is on the current page:
         * Feedback renders it only on the main reporting page. A plugin that asks for the user's attention with
         * its own banner or popup, such as an NPS survey, posts this event with `false` and stays
         * hidden while the value comes back true. Feedback does so before its feedback question.
         *
         * A plugin that shows its own survey invitation can listen and set the value to true
         * while it is shown. No listener sets it back to false.
         *
         * **Example**
         *
         *     $isActive = false;
         *     Piwik::postEvent('Feedback.isSurveyBannerActive', [&$isActive]);
         *     if (!$isActive) {
         *         // show the banner
         *     }
         *
         * @param bool &$isSurveyBannerActive Set to true while a survey invitation is active;
         *                                    otherwise left unchanged.
         */
        Piwik::postEvent('Feedback.isSurveyBannerActive', [&$isSurveyBannerActive]);

        return $isSurveyBannerActive;
    }

    private function getIdSiteFromRequest(): ?int
    {
        // a malformed idSite falls back to no site too, where only campaigns without userTypes match
        $idSite = Request::fromRequest()->getIntegerParameter('idSite', 0);

        return $idSite > 0 ? $idSite : null;
    }

    // needs to be protected not private for testing purpose
    protected function isDisabledInTestMode()
    {
        return defined('PIWIK_TEST_MODE') && PIWIK_TEST_MODE && !Common::getRequestVar('forceFeedbackTest', false);
    }
}
