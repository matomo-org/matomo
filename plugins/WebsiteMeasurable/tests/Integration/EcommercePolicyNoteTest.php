<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\WebsiteMeasurable\tests\Integration;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Plugin\SettingsProvider;
use Piwik\Policy\CnilPolicy;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Ecommerce is the one setting a compliance policy restricts without determining: the site stays an
 * ecommerce site, so the field keeps its stored value and stays editable, and only says where the
 * restriction comes from.
 *
 * @group WebsiteMeasurable
 * @group Plugins
 */
class EcommercePolicyNoteTest extends IntegrationTestCase
{
    /** @var int */
    private $idSite;

    public function setUp(): void
    {
        parent::setUp();

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', $ecommerce = 1);

        // the notes are asserted on their English text, to check where the link sits in it
        Fixture::loadAllTranslations();
        FakeAccess::clearAccess(true);
    }

    public function tearDown(): void
    {
        // only a superuser can reset the policy, and only while the config file does not pin it
        FakeAccess::clearAccess(true);
        Config::getInstance()->CnilPolicy = [];
        CnilPolicy::setActiveStatus(null, false);
        CnilPolicy::setActiveStatus($this->idSite, false);
        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    public function testNoNoteIsShownWhileNoPolicyIsEnforced(): void
    {
        $inlineHelp = $this->getEcommerceInlineHelp();

        $this->assertStringNotContainsString('is enforced', $inlineHelp);
    }

    public function testInstanceWideEnforcementIsReportedOnTheWebsitesOwnSetting(): void
    {
        CnilPolicy::setActiveStatus(null, true);

        $inlineHelp = $this->getEcommerceInlineHelp();

        $this->assertStringContainsString(
            'CNIL Compliance is enforced for all websites in this Matomo instance. Ecommerce can stay enabled, but the policy limits the ecommerce data Matomo collects.',
            $inlineHelp
        );
        $this->assertComplianceLinkIsInSentence($inlineHelp);
    }

    public function testTheComplianceOverviewIsNamedWithoutALinkForAUserWhoIsNotASuperUser(): void
    {
        CnilPolicy::setActiveStatus(null, true);
        // a site admin sees the note, but cannot open the compliance overview
        FakeAccess::clearAccess(false, [$this->idSite]);

        $inlineHelp = $this->getEcommerceInlineHelp();

        $this->assertStringContainsString(
            'the policy limits the ecommerce data Matomo collects. Superusers can change this from the privacy compliance overview.',
            $inlineHelp
        );
        $this->assertStringNotContainsString('module=PrivacyManager', $inlineHelp);
    }

    public function testConfigFileEnforcementNamesNoComplianceOverview(): void
    {
        Config::getInstance()->CnilPolicy = ['cnil_v1_policy_enabled' => 1];

        $inlineHelp = $this->getEcommerceInlineHelp();

        $this->assertStringContainsString(
            'CNIL Compliance is enforced for all websites in this Matomo instance by your configuration file. Ecommerce can stay enabled, but the policy limits the ecommerce data Matomo collects.',
            $inlineHelp
        );
        $this->assertStringNotContainsString('privacy compliance overview', $inlineHelp);
        $this->assertStringNotContainsString('module=PrivacyManager', $inlineHelp);
    }

    public function testWebsiteLevelEnforcementIsReportedAsSuch(): void
    {
        CnilPolicy::setActiveStatus($this->idSite, true);

        $inlineHelp = $this->getEcommerceInlineHelp();

        $this->assertStringContainsString(
            'CNIL Compliance is enforced for this website. Ecommerce can stay enabled, but the policy limits the ecommerce data Matomo collects.',
            $inlineHelp
        );
        $this->assertComplianceLinkIsInSentence($inlineHelp);
    }

    public function testTheFieldKeepsItsStoredValueAndStaysEditable(): void
    {
        CnilPolicy::setActiveStatus(null, true);

        $ecommerce = $this->getEcommerceSetting();

        // the policy restricts what ecommerce tracking collects, not whether ecommerce is on
        $this->assertSame(1, (int) $ecommerce->getValue());
        $this->assertArrayNotHasKey('disabled', $ecommerce->configureField()->uiControlAttributes);
    }

    private function assertComplianceLinkIsInSentence(string $inlineHelp): void
    {
        $this->assertMatchesRegularExpression(
            '/Superusers can change this from the <a href="index\.php\?[^"]*">privacy compliance overview<\/a>\.$/',
            $inlineHelp
        );
        $this->assertStringContainsString('module=PrivacyManager', $inlineHelp);
        $this->assertStringContainsString('action=compliance', $inlineHelp);
        $this->assertStringContainsString('idSite=' . $this->idSite, $inlineHelp);
    }

    private function getEcommerceSetting()
    {
        /** @var SettingsProvider $provider */
        $provider = StaticContainer::get(SettingsProvider::class);

        return $provider->getMeasurableSettings('WebsiteMeasurable', $this->idSite)->ecommerce;
    }

    private function getEcommerceInlineHelp(): string
    {
        return $this->getEcommerceSetting()->configureField()->inlineHelp;
    }
}
