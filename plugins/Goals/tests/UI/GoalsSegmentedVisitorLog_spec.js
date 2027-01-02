/*!
 * Matomo - free/libre analytics platform
 *
 * Segmented visits log opened from a goal's conversions overview
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe("GoalsSegmentedVisitorLog", function () {
    this.fixture = 'Piwik\\Tests\\Fixtures\\SomePageGoalVisitsWithConversions';

    const url = "?module=CoreHome&action=index&idSite=1&period=year&date=2009-01-01#?idSite=1&period=year&date=2009-01-01&category=Goals_Goals&subcategory=1";
    const visitsLogProfileLink = '.segmentedVisitorLogPopover .visitor-log-visitor-profile-link';

    it('should show the visits log again when the visitor profile opened from it is closed', async function () {
        await page.goto(url);

        const link = await page.waitForSelector('#widgetGoalsgoalConversionsOverviewidGoal1 a.segmentedlog', {visible: true});
        await link.click();
        await page.waitForSelector(visitsLogProfileLink);
        await page.waitForNetworkIdle();

        await page.evaluate((selector) => {
            $(selector).first().click();
        }, visitsLogProfileLink);
        await page.waitForSelector('#Piwik_Popover .visitor-profile-close', {visible: true});
        await page.waitForNetworkIdle();

        await page.click('#Piwik_Popover .visitor-profile-close');
        await page.waitForNetworkIdle();

        expect(await page.$('#Piwik_Popover .visitor-profile')).to.be.not.ok;
        expect(await page.evaluate((selector) => $(selector).is(':visible'), visitsLogProfileLink)).to.equal(true);
    });
});
