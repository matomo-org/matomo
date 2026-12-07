<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace\tests\Integration\Emails;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Email\ContentGenerator;
use Piwik\Plugins\Marketplace\Emails\RequestTrialNotificationEmail;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\UnsubscribeToken;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\View;
use Piwik\View\HtmlReportEmailHeaderView;

/**
 * @group Marketplace
 * @group PluginTrial
 * @group Plugins
 */
class RequestTrialNotificationEmailTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
    }

    public function tearDown(): void
    {
        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function testBodyLinksToTheMarketplaceUnsubscribePageForTheRecipient()
    {
        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'PremiumPlugin', 'Premium Plugin', 'abc123');
        $body = html_entity_decode($email->getBodyHtml());

        self::assertStringContainsString(
            'index.php?module=Marketplace&action=unsubscribeTrialRequestEmails&login=some.user&token=abc123',
            $body
        );
        self::assertStringContainsString('To unsubscribe from plugin request email notifications, please follow this link:', $body);
        self::assertStringNotContainsString('To unsubscribe from this report', $body);
    }

    public function testAnInstallRequestAsksToInstallThePlugin()
    {
        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'FreePlugin', 'Free Plugin', null, RequestHistory::REQUEST_TYPE_INSTALL);
        $body = html_entity_decode($email->getBodyHtml());

        self::assertSame('Matomo user request: install the Free Plugin plugin', $email->getSubject());
        self::assertStringContainsString('has requested to install the Free Plugin plugin.', $body);
        self::assertStringContainsString('Click on "Install"', $body);
        self::assertStringNotContainsString('free trial', strtolower($body));
    }

    public function testATrialRequestLinksToManageRequestsWhenPluginRequestsAreOn()
    {
        Config::getInstance()->General['plugin_trial_request_expiration_in_days'] = 28;

        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'PremiumPlugin', 'Premium Plugin', 'abc123');
        $body = html_entity_decode($email->getBodyHtml());

        self::assertStringContainsString('index.php?module=Marketplace&action=manageRequests">your Matomo instance</a>', $body);
        self::assertStringContainsString('Find the Premium Plugin plugin on the Pending tab', $body);
        self::assertStringContainsString('Start a trial or buy the plugin from its row', $body);
        self::assertStringContainsString('Install and activate the plugin from the Marketplace, which approves the request', $body);
        self::assertStringNotContainsString('Go to the Marketplace', $body);
    }

    public function testATrialRequestLinksToTheMarketplaceWhenPluginRequestsAreOff()
    {
        Config::getInstance()->General['plugin_trial_request_expiration_in_days'] = -1;

        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'PremiumPlugin', 'Premium Plugin', 'abc123');
        $body = html_entity_decode($email->getBodyHtml());

        self::assertStringContainsString('index.php?module=Marketplace&action=overview">your Matomo instance</a>', $body);
        self::assertStringContainsString('Go to the Marketplace', $body);
        self::assertStringContainsString('Click on "Start free trial"', $body);
        self::assertStringNotContainsString('action=manageRequests', $body);
    }

    public function testAnInstallRequestLinksToTheMarketplaceWhenPluginRequestsAreOn()
    {
        Config::getInstance()->General['plugin_trial_request_expiration_in_days'] = 28;

        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'FreePlugin', 'Free Plugin', 'abc123', RequestHistory::REQUEST_TYPE_INSTALL);
        $body = html_entity_decode($email->getBodyHtml());

        self::assertStringContainsString('index.php?module=Marketplace&action=overview">your Matomo instance</a>', $body);
        self::assertStringContainsString('Go to the Marketplace', $body);
        self::assertStringNotContainsString('action=manageRequests', $body);
    }

    public function testBodySignsTheUnsubscribeLinkWhenNoTokenIsPassed()
    {
        (new UsersModel())->addUser('some.user', 'password', 'some.user@example.org', Date::now()->getDatetime());
        $email = new RequestTrialNotificationEmail('some.user', 'some.user@example.org', 'PremiumPlugin', 'Premium Plugin');

        $token = StaticContainer::get(UnsubscribeToken::class)->generate('some.user');
        self::assertNotNull($token);
        self::assertStringContainsString('login=some.user&token=' . $token, html_entity_decode($email->getBodyHtml()));
    }

    public function testBodyLeavesOutTheUnsubscribeLineWhenTheUserDoesNotExist()
    {
        $email = new RequestTrialNotificationEmail('missing.user', 'missing.user@example.org', 'PremiumPlugin', 'Premium Plugin');
        $body = html_entity_decode($email->getBodyHtml());

        self::assertStringNotContainsString('unsubscribeTrialRequestEmails', $body);
        self::assertStringNotContainsString('To unsubscribe from plugin request email notifications', $body);
    }

    public function testScheduledReportFooterKeepsTheReportWording()
    {
        $footer = new View('@CoreHome/ReportRenderer/_htmlReportFooter.twig');
        HtmlReportEmailHeaderView::assignCommonParameters($footer);
        $footer->unsubscribeLink = 'https://example.org/unsubscribe';

        self::assertStringContainsString('To unsubscribe from this report please follow this link:', $footer->render());
    }

    public function testDefaultBodyHasNoUnsubscribeLine()
    {
        $body = StaticContainer::get(ContentGenerator::class)->generateHtmlContent('body');

        self::assertStringNotContainsString('unsubscribe', strtolower($body));
    }
}
