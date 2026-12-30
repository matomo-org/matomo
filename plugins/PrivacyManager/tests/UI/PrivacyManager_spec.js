/*!
 * Matomo - free/libre analytics platform
 *
 * Screenshot integration tests.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe("PrivacyManager", function () {
    this.fixture = "Piwik\\Plugins\\PrivacyManager\\tests\\Fixtures\\MultipleSitesMultipleVisitsFixture";

    var generalParams = 'idSite=1&period=day&date=2017-01-02',
        urlBase = '?module=PrivacyManager&' + generalParams + '&action=';

    async function resetPrivacySettings()
    {
        await testEnvironment.callApi('PrivacyManager.setAnonymizeIpSettings', {
            anonymizeIPEnable: false,
            ipAddressMaskLength: 0,
            useAnonymizedIpForVisitEnrichment: false,
            anonymizeUserId: false,
            anonymizeOrderId: false,
            anonymizeReferrer: '',
            forceCookielessTracking: false,
            randomizeConfigId: false,
        });

        for (const idSiteSpecific of [1, 2]) {
            await testEnvironment.callApi('PrivacyManager.setAnonymizeIpSettings', {
                anonymizeIPEnable: false,
                ipAddressMaskLength: 0,
                useAnonymizedIpForVisitEnrichment: false,
                anonymizeUserId: false,
                anonymizeOrderId: false,
                anonymizeReferrer: '',
                forceCookielessTracking: false,
                randomizeConfigId: false,
                idSiteSpecific,
                useSiteSpecificSettings: false,
            });
        }
    }

    before(async function () {
        testEnvironment.pluginsToLoad = ['PrivacyManager'];
        await testEnvironment.save();
        await resetPrivacySettings();
    });

    after(async function () {
        await resetPrivacySettings();
    });

    async function setAnonymizeStartEndDate()
    {
        // make sure tests do not fail every day
        await page.waitForSelector('input.anonymizeStartDate');
        await page.waitForSelector('input.anonymizeEndDate');
        await page.waitForTimeout(100);
        await page.evaluate(function () {
            $('input.anonymizeStartDate').val('2018-03-02').change();
        });
        await page.waitForTimeout(100);
        await page.evaluate(function () {
            $('input.anonymizeEndDate').val('2018-03-02').change();
        });
        await page.waitForTimeout(100);
    }

    async function loadActionPage(action)
    {
        await page.goto('about:blank');
        await page.goto(urlBase + action);
        await page.waitForNetworkIdle();

        if (action === 'privacySettings') {
            await setAnonymizeStartEndDate();
        }
    }

    async function selectModalButton(button)
    {
        var elem = await page.jQuery('.modal.open .modal-footer a:contains('+button+')');
        await elem.click();
        await page.waitForTimeout(500);
        await page.waitForNetworkIdle();
    }

    async function typeUserPassword()
    {
        var elem = await page.jQuery('.modal.open #currentUserPassword');
        await elem.type(superUserPassword);
        await page.waitForTimeout(100);
    }

    async function findDataSubjects()
    {
        await page.click('.findDataSubjects .btn');
        await page.waitForNetworkIdle();
        await page.waitForTimeout(250);
    }

    async function selectSite(id)
    {
        await page.click('.siteSelector a.title');
        await page.click('.siteSelector .mtm-dropdownPanel__menu a[href*="idSite=' + id + '"]');
        await page.waitForNetworkIdle();
    }

    // the requirements are listed in the order each setting asks for, not in the order the
    // plugins holding them happen to be discovered in. The rows Matomo cannot enforce from
    // the page stay at the end
    const expectedComplianceOrder = [
        'IP Anonymisation Enabled',
        'IP Address Mask Length Configured',
        'PII Data Filtering Enabled',
        'User ID Tracking Disabled',
        'Device Model Detection Disabled',
        'Screen Resolution Detection Disabled',
        'Major Browser and OS Versions',
        'Visits Log and Visitor Profiles Disabled',
        'Segment Availability Restricted',
        'Segmented Data Rounding Enabled',
        'Referrer Anonymisation Enabled',
        'Campaign Parameter Masking Enabled',
        'Ecommerce Data Collection Restricted',
        'Ecommerce Order ID Anonymisation Enabled',
        'Raw Data Retention Configured',
        'Third-Party Cookies Disabled',
        'Opt-Out Configured',
    ];

    async function complianceSettingNames()
    {
        return await page.evaluate(() => Array.from(
            document.querySelectorAll('table.dataTable.compliance tbody tr td:first-child')
        ).map((cell) => cell.innerText.trim()));
    }

    async function complianceScopeState()
    {
        return await page.evaluate(() => {
            const checked = document.querySelector('input[name="complianceScope"]:checked');
            const selector = document.querySelector('#complianceSite a.title');
            const notice = document.querySelector('.complianceScopeNotice');
            const overrideNote = document.querySelector('.complianceScopeOverrideNote');

            return {
                scope: checked ? checked.value : null,
                hasSiteSelector: !!selector,
                selectedSite: selector ? selector.innerText.trim() : null,
                notice: notice ? notice.innerText.trim() : null,
                overrideNote: overrideNote ? overrideNote.innerText.trim() : null,
                // true for either compliance dashboard, so the scope assertions below do not
          // depend on the GranularPrivacyCompliance feature flag
          hasDashboard: !!document.querySelector('.compliance table.dataTable'),
            };
        });
    }

    async function selectComplianceScope(scope)
    {
        await page.click('#complianceScope' + scope);
        await page.waitForNetworkIdle();
        await page.waitForTimeout(250);
    }

    async function anonymizePastData()
    {
        await page.click('.anonymizePastData .btn');
        await page.waitForTimeout(1000); // wait for animation
    }

    async function deleteDataSubjects()
    {
        await page.evaluate(() => $('.deleteDataSubjects input').click());
        await page.waitForTimeout(500); // wait for animation
    }

    async function selectStartsWith()
    {
        await page.click('.metricMatchBlock input');
        await page.click('.metricMatchBlock ul.select-dropdown li:nth-child(5)');
    }

    async function enterSegmentMatchValue(value) {
        await page.evaluate(theVal => {
            $('.metricValueBlock input').each(function (index) {
                $(this).val(theVal).change();
            });
        }, value);
        await page.waitForTimeout(200);
    }

    async function selectVisitColumn(title)
    {
        await page.waitForTimeout(100);
        await page.evaluate(function () {
            $('.selectedVisitColumns:last input.select-dropdown').click();
        });
        await page.waitForTimeout(100);
        await page.evaluate(title => {
            $('.selectedVisitColumns:last .dropdown-content li:contains(' + title + ')').click();
        }, title);
        await page.waitForTimeout(100);
    }

    async function selectActionColumn(title)
    {
        await page.waitForTimeout(100);
        await page.evaluate(function () {
            $('.selectedActionColumns:last input.select-dropdown').click();
        });
        await page.waitForTimeout(100);
        await page.evaluate(theTitle => {
            $('.selectedActionColumns:last .dropdown-content li:contains(' + theTitle + ')').click();
        }, title);
        await page.waitForTimeout(100);
    }

    async function capturePage(screenshotName) {
        await page.waitForNetworkIdle();
        const pageWrap = await page.$('.pageWrap,#notificationContainer,.modal.open');
        const screenshot = await pageWrap.screenshot();
        expect(screenshot).to.matchImage(screenshotName);
    }

    async function captureAnonymizeLogData(screenshotName) {
        await page.waitForNetworkIdle();
        expect(await page.screenshotSelector('.logDataAnonymizer,#notificationContainer,.modal.open,.logDataAnonymizer table')).to.matchImage(screenshotName);
    }

    async function captureModal(screenshotName) {
        await page.waitForNetworkIdle();
        const modal = await page.$('.modal.open');
        expect(await modal.screenshot()).to.matchImage(screenshotName);
    }

    async function confirmPassword() {
        await page.$('.confirm-password-modal.open', { visible: true });
        await page.waitForTimeout(300);

        await page.evaluate((superUserPassword) => {
            $('.confirm-password-modal input[name=currentUserPassword]:visible')
                .val(superUserPassword)
                .change();
            // settings that schedule data deletion also ask for the word to be typed out
            $('.confirm-password-modal input[name=deleteConfirmation]:visible')
                .val('delete')
                .change();
        }, superUserPassword);

        await page.waitForTimeout(250);
        await (await page.jQuery('.confirm-password-modal.open .modal-close:not(.modal-no):visible')).click();
        await page.$('.confirm-password-modal.open', { hidden: true });
        await page.waitForTimeout(300);
        await page.waitForNetworkIdle();
    }

    it('should load privacy opt out page', async function() {
        await loadActionPage('usersOptOut');
        await capturePage('users_opt_out_default');
    });

    it('should load privacy asking for consent page', async function() {
        await loadActionPage('consent');
        await capturePage('consent_default');
    });

    it('should load GDPR overview page', async function() {
        testEnvironment.overrideConfig('Deletelogs', 'delete_logs_enable', '1');
        testEnvironment.overrideConfig('Deletelogs', 'delete_logs_older_than', '95');
        testEnvironment.overrideConfig('Deletereports', 'delete_reports_enable', '1');
        testEnvironment.overrideConfig('Deletereports', 'delete_reports_older_than', '131');
        testEnvironment.save();
        await loadActionPage('gdprOverview');

        await capturePage('gdpr_overview');
    });

    it('should load GDPR overview page', async function() {
        testEnvironment.overrideConfig('Deletelogs', 'delete_logs_enable', '0');
        testEnvironment.overrideConfig('Deletereports', 'delete_reports_enable', '0');
        testEnvironment.save();
        await loadActionPage('gdprOverview');

        await capturePage('gdpr_overview_no_retention');
    });


    it('should load ePrivacy Laws page', async function() {
        await loadActionPage('ePrivacyLaws');
        await page.waitForSelector('.eprivacyLaws');

        await capturePage('eprivacy_laws');
    });

    it('should load understanding your legal obligations page', async function() {
        await loadActionPage('understandingYourLegalObligations');

        await capturePage('understanding_your_legal_obligations');

    });

    it('should load privacy settings page', async function() {
        await loadActionPage('privacySettings');
        await page.waitForNetworkIdle();
        await capturePage('privacy_settings_default');
    });

    it('should require password when setting config id randomisation on', async function() {
        await loadActionPage('privacySettings');
        await page.waitForNetworkIdle();

        await page.waitForSelector('div.randomizeConfigIdField label');
        await page.click('div.randomizeConfigIdField label');
        await page.click('#anonymizeIPAnchor input.btn[value=Save]');
        await page.waitForSelector('.modal-overlay');

        await capturePage('config_id_randomisation_on_password_required');
    });

    it('should save config id randomisation setting after entering password', async function() {
        await confirmPassword();
        await page.waitForNetworkIdle();

        await capturePage('config_id_randomisation_on');
    });

    it('should not require password when setting config id randomisation off', async function() {
        await loadActionPage('privacySettings');
        await page.waitForNetworkIdle();

        await page.waitForSelector('div.randomizeConfigIdField label');
        await page.click('div.randomizeConfigIdField label');
        await page.click('#anonymizeIPAnchor input.btn[value=Save]');

        await capturePage('config_id_randomisation_off_password_not_required');
    });

    it('should anonymize ip and visit column', async function() {
        await loadActionPage('privacySettings');
        await page.waitForNetworkIdle();

        await page.waitForSelector('[name="anonymizeIp"] label');
        await page.click('[name="anonymizeIp"] label');
        await selectVisitColumn('config_browser_name');
        await selectVisitColumn('config_cookie');

        await captureAnonymizeLogData('anonymizelogdata_anonymizeip_and_visit_column_prefilled');
    });

    it('should show a confirmation message before executing any anonymization', async function() {
        await anonymizePastData();

        await captureModal('anonymizelogdata_anonymizeip_and_visit_column_confirmation_message');
    });

    it('should be able to cancel anonymization of past data', async function() {
        await selectModalButton('Cancel');

        await captureAnonymizeLogData('anonymizelogdata_anonymizeip_and_visit_column_cancelled');
    });

    it('should be able to confirm anonymization of past data', async function() {
        await anonymizePastData();
        await typeUserPassword();
        await selectModalButton('Confirm');
        await setAnonymizeStartEndDate();

        await captureAnonymizeLogData('anonymizelogdata_anonymizeip_and_visit_column_confirmed');
    });

    it('should prefill anonymize location and action column', async function() {
        await loadActionPage('privacySettings');
        await page.click('[name="anonymizeLocation"] label');
        await page.click('[name="anonymizeTheUserId"] label');
        await page.waitForTimeout(500);
        await selectActionColumn('time_spent_ref_action');
        await selectActionColumn('idaction_content_name');

        await captureAnonymizeLogData('anonymizelogdata_anonymizelocation_anduserid_and_action_column_prefilled');
    });

    it('should confirm anonymize location and action column', async function() {
        await anonymizePastData();
        await typeUserPassword();
        await selectModalButton('Confirm');
        await page.waitForTimeout(1000);
        await setAnonymizeStartEndDate();

        await captureAnonymizeLogData('anonymizelogdata_anonymizelocation_anduserid_and_action_column_confirmed');
    });

    it('should anonymize only one site and different date pre filled', async function() {
        await page.click('.form-group #anonymizeSite .title');
        await page.waitForTimeout(1000);
        await page.click(".form-group #anonymizeSite [title='Site 1']");
        await page.click('[name="anonymizeIp"] label');
        await page.waitForTimeout(100);
        await page.evaluate(function () {
            $('input.anonymizeStartDate').val('2017-01-01').change();
        });
        await page.waitForTimeout(100);
        await page.evaluate(function () {
           $('input.anonymizeEndDate').val('2017-02-14').change();
        });
        await page.waitForTimeout(100);

        await captureAnonymizeLogData('anonymizelogdata_one_site_and_custom_date_prefilled');
    });

    it('should anonymize only one site and different date confirmed', async function() {
        await anonymizePastData();
        await typeUserPassword();
        await selectModalButton('Confirm');
        await page.waitForTimeout(1000);
        await setAnonymizeStartEndDate();

        await captureAnonymizeLogData('anonymizelogdata_one_site_and_custom_date_confirmed');
    });

    it('should ask for the deletion to be typed out when enabling raw data deletion', async function() {
        await loadActionPage('privacySettings');
        await page.waitForNetworkIdle();

        await page.waitForSelector('#deleteLogSettingEnabled label', { visible: true });
        await page.click('#deleteLogSettingEnabled label');
        await page.waitForTimeout(250);
        await (await page.jQuery('#deleteLogsAnchor input.btn[value=Save]')).click();
        await page.waitForSelector('.modal-overlay');
        await page.waitForTimeout(500);

        await captureModal('delete_logs_type_delete_required');
    });

    it('should allow confirming once the deletion has been typed out', async function() {
        await page.evaluate((password) => {
            $('.confirm-password-modal.open input[name=deleteConfirmation]:visible')
                .val('delete')
                .change();
            $('.confirm-password-modal.open input[name=currentUserPassword]:visible')
                .val(password)
                .change();
        }, superUserPassword);
        await page.waitForTimeout(250);

        await captureModal('delete_logs_type_delete_given');

        // leave the setting as it was found, the save is deliberately not gone through with
        await (await page.jQuery('.confirm-password-modal.open .modal-no:visible')).click();
        await page.waitForTimeout(300);
    });

    it('should list only the configured maximum of visits in the GDPR tools', async function() {
        testEnvironment.overrideConfig('General', 'gdpr_tools_max_visits', 2);
        await testEnvironment.save();

        try {
            await loadActionPage('gdprTools');
            await selectStartsWith();
            await enterSegmentMatchValue('10');
            await findDataSubjects();

            await page.waitForSelector('.manageGdpr .entityTable tbody tr[title]', { visible: true });
            const rows = await page.$$eval('.manageGdpr .entityTable tbody tr[title]', (rows) => rows.length);
            expect(rows).to.equal(2);
            const truncatedRow = await page.waitForSelector('.manageGdpr .entityTable tbody tr:first-child', { visible: true });
            const truncated = await truncatedRow.evaluate((row) => row.textContent);
            expect(truncated).to.contain('truncated to the first 2 visits');
        } finally {
            delete testEnvironment.configOverride.General.gdpr_tools_max_visits;
            await testEnvironment.save();
        }
    });

    it('should load GDPR tools page', async function() {
        await loadActionPage('gdprTools');

        await capturePage('gdpr_tools_default');
    });

    it('should show no visitor found message', async function() {
        await enterSegmentMatchValue('userfoobar');
        await findDataSubjects();
        await page.waitForSelector('.manageGdpr tr');
        await page.mouse.move(-10, -10);

        await capturePage('gdpr_tools_no_visits_found');
    });

    it('should find visits', async function() {
        await selectStartsWith();
        await enterSegmentMatchValue('10');
        await findDataSubjects();

        await capturePage('gdpr_tools_visits_found');
    });

    it('should be able to show visitor profile', async function() {
        var elem = await page.jQuery('.visitorLogTooltip:first');
        await elem.click();
        await page.mouse.move(-10, -10);
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.ui-dialog')).to.matchImage('gdpr_tools_visits_showprofile');
    });

    it('should be able to add IP to segment search with one click', async function() {
        await page.click('#Piwik_Popover .visitor-profile-close');
        var elem = await page.jQuery('.visitorIp:first a');
        await elem.click();
        await page.waitForNetworkIdle();

        await capturePage('gdpr_tools_enrich_segment_by_ip');
    });

    it('should be able to uncheck a visit', async function() {
        await page.click('.entityTable tbody tr:nth-child(2) .checkInclude label');
        await page.mouse.move(-10, -10);
        await capturePage('gdpr_tools_uncheck_one_visit');
    });

    it('should ask for confirmation before deleting any visit', async function() {
        await deleteDataSubjects();
        const modal = await page.waitForSelector('.modal.open', { visible: true });
        expect(await modal.screenshot()).to.matchImage('gdpr_tools_delete_visit_unconfirmed');
    });

    it('should be able to cancel deletion and not delete any data', async function() {
        await selectModalButton('No');
        await page.waitForTimeout(500);
        await capturePage('gdpr_tools_delete_visit_cancelled');
    });

    it('should verify really no data deleted', async function() {
        await loadActionPage('gdprTools');
        await page.waitForTimeout(1000);
        await selectStartsWith();
        await enterSegmentMatchValue('10');
        await findDataSubjects();
        await page.click('.entityTable tbody tr:nth-child(2) .checkInclude label');
        // Move the cursor off the row so it isn't left in a :hover state in the capture.
        await page.mouse.move(0, 0);

        await capturePage('gdpr_tools_delete_visit_cancelled_verified_no_data_deleted');
    });

    it('should be able to confirm deletion and then actually delete data', async function() {
        await deleteDataSubjects();
        await selectModalButton('Yes');

        await capturePage('gdpr_tools_delete_visit_confirmed');
    });

    it('should hide GDPR tool and show message when selecting site with visitor logs or profiles disabled', async function() {
        await selectSite('3');
        await page.waitForSelector('.dataUnavailable strong');
        expect(await page.screenshotSelector('.manageGdpr')).to.matchImage('gdpr_tools_disabled_site');
    });

    it('should work to use userid segment for a site with visits log and profile enabled', async function() {
        await loadActionPage('gdprTools');
        await selectSite('1');
        await enterSegmentMatchValue('userId203');
        await findDataSubjects();
        expect(await page.screenshotSelector('.manageGdpr')).to.matchImage('gdpr_tools_userid');
    });

    it('should load compliance page', async function() {
        await page.goto('?module=CoreAdminHome&action=home&idSite=1&period=day&date=yesterday');
        await page.waitForNetworkIdle();

        await page.waitForTimeout(150);

        await (await page.jQuery('li.menuTab:contains(Privacy) > a')).click();

        await page.waitForTimeout(150);

        const complianceMenuSelector = 'li.menuTab.active li a[href*="compliance"]';

        await page.waitForSelector(complianceMenuSelector);
        await page.click(complianceMenuSelector);

        await page.waitForNetworkIdle();
        await page.waitForSelector('.compliance', { visible: true });
        await page.waitForSelector('table.dataTable.compliance', { visible: true });

        // reaching the page through the menu always starts on the global configuration
        const state = await complianceScopeState();
        expect(state.scope).to.equal('all');
        expect(state.hasSiteSelector).to.equal(false);
        expect(state.notice).to.equal('You are currently configuring settings for all websites.');

        expect(await complianceSettingNames()).to.deep.equal(expectedComplianceOrder);

        expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance');
    });

    it('should show compliance is enforced when checkbox is selected', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();

      await page.waitForSelector('.compliance', { visible: true });
      await (await page.jQuery('#site-1-cnil_v1-enableFeature')).click();
      await page.waitForTimeout(150);
      await (await page.jQuery('.site-1-cnil_v1-save input')).click();
      await page.waitForTimeout(150);
      await confirmPassword();

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_enforced');
    });

    it('should load a new compliance page when site selector is changed', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await selectSite(2);

      const state = await complianceScopeState();
      expect(state.scope).to.equal('site');
      expect(state.selectedSite).to.equal('Site 2');
      expect(state.notice).to.equal('You are currently configuring settings for Site 2 only.');
      expect(state.hasDashboard).to.equal(true);

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_different_site');
    });

    it('should configure all websites when no scope is requested', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1');
      await page.waitForNetworkIdle();

      const state = await complianceScopeState();
      expect(state.scope).to.equal('all');
      expect(state.hasSiteSelector).to.equal(false);
      expect(state.hasDashboard).to.equal(true);
    });

    it('should configure all websites when idSite equals all', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=all');
      await page.waitForNetworkIdle();

      const state = await complianceScopeState();
      expect(state.scope).to.equal('all');
      expect(state.hasSiteSelector).to.equal(false);
      expect(state.overrideNote).to.equal('Enabling settings under All Websites applies them to'
        + ' every website and overrides any website-specific settings. Disabling them here does'
        + ' not turn them off for websites that enable them individually.');
      expect(state.notice).to.equal('You are currently configuring settings for all websites.');
    });

    it('should configure a single website when one is requested', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=2&complianceScope=site');
      await page.waitForNetworkIdle();

      const state = await complianceScopeState();
      expect(state.scope).to.equal('site');
      expect(state.hasSiteSelector).to.equal(true);
      expect(state.selectedSite).to.equal('Site 2');
      expect(state.notice).to.equal('You are currently configuring settings for Site 2 only.');
      expect(state.hasDashboard).to.equal(true);
    });

    it('should only show the website selector once a single website is being configured', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=all');
      await page.waitForNetworkIdle();

      await selectComplianceScope('site');

      // no website has been picked yet, so there is nothing to configure
      let state = await complianceScopeState();
      expect(state.scope).to.equal('site');
      expect(state.hasSiteSelector).to.equal(true);
      expect(state.selectedSite).to.equal('Select a website');
      expect(state.notice).to.equal(null);
      expect(state.hasDashboard).to.equal(false);

      await selectSite(3);

      state = await complianceScopeState();
      expect(state.selectedSite).to.equal('Site 3');
      expect(state.notice).to.equal('You are currently configuring settings for Site 3 only.');
      expect(state.hasDashboard).to.equal(true);

      await selectComplianceScope('all');

      state = await complianceScopeState();
      expect(state.hasSiteSelector).to.equal(false);
      expect(state.notice).to.equal('You are currently configuring settings for all websites.');
      expect(state.hasDashboard).to.equal(true);
    });

    it('should not offer All Websites inside the website selector', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site');
      await page.waitForNetworkIdle();

      await page.click('#complianceSite a.title');
      await page.waitForTimeout(250);

      const entries = await page.evaluate(
        () => Array.from(document.querySelectorAll('#complianceSite .dropdown a'))
          .map((link) => link.innerText.trim()),
      );

      expect(entries).to.not.include('All Websites');
    });

    async function complianceBlocksWithOnlyFeatureFlag(featureFlag) {
      testEnvironment.overrideConfig('FeatureFlags', {
        [featureFlag]: 'enabled',
      });
      testEnvironment.save();

      try {
        await page.goto('?module=PrivacyManager&action=compliance&idSite=all');
        await page.waitForNetworkIdle();
        await page.waitForSelector('table.dataTable.compliance', { visible: true });

        return await page.evaluate(() => ({
          hasHybridTracking: !!document.querySelector('.hybridTracking'),
          hasGranularTable: !!document.querySelector('table.granularCompliance'),
          hasSimpleTable: !!document.querySelector('table.dataTable.compliance:not(.granularCompliance)'),
        }));
      } finally {
        delete testEnvironment.configOverride.FeatureFlags;
        testEnvironment.save();
      }
    }

    it('should show hybrid tracking above the simple overview when only its feature flag is enabled', async function() {
      expect(await complianceBlocksWithOnlyFeatureFlag('HybridTracking_feature')).to.deep.equal({
        hasHybridTracking: true,
        hasGranularTable: false,
        hasSimpleTable: true,
      });
    });

    it('should show the granular dashboard without hybrid tracking when only its feature flag is enabled', async function() {
      expect(await complianceBlocksWithOnlyFeatureFlag('GranularPrivacyCompliance_feature')).to.deep.equal({
        hasHybridTracking: false,
        hasGranularTable: true,
        hasSimpleTable: false,
      });
    });

    it('should hide the policy controls when policy is enabled via config', async function() {
      testEnvironment.overrideConfig('CnilPolicy', {
        cnil_v1_policy_enabled: '1',
      });
      testEnvironment.save();

      await page.goto('?module=PrivacyManager&action=compliance&idSite=all');
      await page.waitForNetworkIdle();

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_config_enabled');
    });

    it('should show the granular dashboard as read only when policy is enabled via config', async function() {
      // self-contained: set the feature flags and the policy here instead of relying on the previous test
      testEnvironment.overrideConfig('FeatureFlags', {
        GranularPrivacyCompliance_feature: 'enabled',
        HybridTracking_feature: 'enabled',
      });
      testEnvironment.overrideConfig('CnilPolicy', {
        cnil_v1_policy_enabled: '1',
      });
      testEnvironment.save();

      try {
        await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
          + '&period=day&date=yesterday');
        await page.waitForNetworkIdle();
        await page.waitForSelector('table.granularCompliance', { visible: true });

        expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_granular_config_enabled');
      } finally {
        delete testEnvironment.configOverride.CnilPolicy;
        testEnvironment.save();
      }
    });

    it('should show the granular dashboard with per setting toggles', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('table.granularCompliance', { visible: true });

      // the scope selector sits above the granular dashboard as well
      const state = await complianceScopeState();
      expect(state.scope).to.equal('site');
      expect(state.selectedSite).to.equal('Site 1');
      expect(state.notice).to.equal('You are currently configuring settings for Site 1 only.');

      expect(await complianceSettingNames()).to.deep.equal(expectedComplianceOrder);

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_granular');
    });

    it('should mark a toggled setting as applies on save until it is saved', async function() {
      await page.click('.switch-DevicesDetection-DeviceModelDetectionDisabled .lever');
      await page.waitForTimeout(150);

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_granular_toggle_pending');
    });

    it('should save toggled settings after password confirmation', async function() {
      await (await page.jQuery('.granularCompliance-cnil_v1-save input')).click();
      await page.waitForTimeout(150);
      await confirmPassword();
      await page.waitForNetworkIdle();
      await page.waitForTimeout(250);

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_granular_saved');
    });

    it('should turn all toggles on when using enforce all settings', async function() {
      await page.click('.granularComplianceEnforceAllButton');
      await page.waitForTimeout(150);

      expect(await page.screenshotSelector('.compliance')).to.matchImage('compliance_granular_enforce_all_pending');
    });

    it('should show the granular dashboard when configuring all websites', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('table.granularCompliance', { visible: true });

      // the default scope reaches the granular dashboard too
      let state = await complianceScopeState();
      expect(state.scope).to.equal('all');
      expect(state.hasSiteSelector).to.equal(false);
      expect(state.notice).to.equal('You are currently configuring settings for all websites.');

      await selectComplianceScope('site');

      state = await complianceScopeState();
      expect(state.hasSiteSelector).to.equal(true);
      expect(state.selectedSite).to.equal('Select a website');
      expect(await page.$('table.granularCompliance')).to.equal(null);
    });

    it('should ask what to do with toggles not saved yet before switching to another website', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('table.granularCompliance', { visible: true });

      await page.click('.switch-DevicesDetection-DeviceModelDetectionDisabled .lever');
      await page.waitForTimeout(150);

      const canSave = () => page.evaluate(
        () => !document.querySelector('.granularCompliance-cnil_v1-save input').disabled,
      );
      const promptText = () => page.evaluate(
        () => document.querySelector('.complianceUnsavedChangesPrompt p').innerText.trim(),
      );
      expect(await canSave()).to.equal(true);

      await selectSite(2);
      await page.waitForSelector('.complianceUnsavedChangesPrompt', { visible: true });
      expect(await promptText()).to.equal('Your changes to the privacy settings for Site 1 have not'
        + ' been saved. Save them for Site 1 or discard them before switching.');

      // cancelling keeps the website and the toggle not saved yet
      await page.click('.complianceUnsavedChangesCancel');
      await page.waitForTimeout(250);

      let state = await complianceScopeState();
      expect(state.selectedSite).to.equal('Site 1');
      expect(state.notice).to.equal('You are currently configuring settings for Site 1 only.');
      expect(await canSave()).to.equal(true);

      // discarding switches to the other website without the toggle
      await selectSite(2);
      await page.waitForSelector('.complianceUnsavedChangesPrompt', { visible: true });
      await page.click('.complianceUnsavedChangesDiscard');
      await page.waitForNetworkIdle();
      await page.waitForSelector('table.granularCompliance', { visible: true });

      state = await complianceScopeState();
      expect(state.selectedSite).to.equal('Site 2');
      expect(state.notice).to.equal('You are currently configuring settings for Site 2 only.');
      expect(await canSave()).to.equal(false);
    });

    async function hybridTrackingState()
    {
        return await page.evaluate(() => {
            const block = document.querySelector('.hybridTracking');
            const toggle = document.querySelector('#hybridTrackingEnabled');
            const note = document.querySelector('.hybridTrackingEnabledForAllWebsites');
            const guideLink = document.querySelector('.hybridTrackingRequirements a');
            const consentedDataNote = document.querySelector('.hybridTracking .hybridTrackingConsentedDataNote');
            const consentedDataNoteLink = consentedDataNote ? consentedDataNote.querySelector('a') : null;

            const policyTable = document.querySelector('table.granularCompliance');

            return {
                // the block sits between the scope selector and the policy tables
                isBeforePolicies: !!block && !!policyTable
                  && !!(block.compareDocumentPosition(policyTable) & Node.DOCUMENT_POSITION_FOLLOWING),
                checked: toggle ? toggle.checked : null,
                disabled: toggle ? toggle.disabled : null,
                hasSaveButton: !!document.querySelector('.hybridTrackingSave'),
                note: note ? note.innerText.trim() : null,
                hasGuideLink: !!guideLink,
                // the note opens the block's content, right under its title
                consentedDataNoteIsFirst: !!consentedDataNote
                  && consentedDataNote.parentElement.firstElementChild === consentedDataNote
                  && !!consentedDataNote.parentElement.previousElementSibling
                  && consentedDataNote.parentElement.previousElementSibling.classList.contains('card-title'),
                hasConsentedDataNoteGuideLink: !!consentedDataNoteLink
                  && consentedDataNoteLink.href.includes('configure-matomo-analytics-for-hybrid-tracking')
                  && consentedDataNoteLink.target === '_blank',
                // the policy tables switch to the consent-aware wording without a page reload
                tablesDescribeConsent: !!policyTable && policyTable.innerText.includes(
                  'masked before storage for visitors who have not given their consent'
                ),
            };
        });
    }

    async function toggleHybridTrackingAndSave()
    {
        await page.click('.hybridTracking .switch .lever');
        await page.waitForTimeout(150);
        await (await page.jQuery('.hybridTrackingSave input')).click();
        await page.waitForTimeout(150);
        await confirmPassword();
        await page.waitForNetworkIdle();
        await page.waitForTimeout(250);
    }

    it('should turn hybrid tracking on for all websites, which every website then measures', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });

      let state = await hybridTrackingState();
      expect(state.isBeforePolicies).to.equal(true);
      expect(state.hasGuideLink).to.equal(true);
      expect(state.consentedDataNoteIsFirst).to.equal(true);
      expect(state.hasConsentedDataNoteGuideLink).to.equal(true);
      expect(state.checked).to.equal(false);
      expect(state.disabled).to.equal(false);
      expect(state.tablesDescribeConsent).to.equal(false);

      await toggleHybridTrackingAndSave();

      state = await hybridTrackingState();
      expect(state.checked).to.equal(true);
      expect(state.tablesDescribeConsent).to.equal(true);
      expect(await page.evaluate(() => $('.hybridTrackingSaveNotifications .notification-success').length)).to.equal(1);

      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });

      // the switch keeps showing the website's own value, which is still off
      state = await hybridTrackingState();
      expect(state.checked).to.equal(false);
      expect(state.disabled).to.equal(false);
      expect(state.hasSaveButton).to.equal(true);
      expect(state.note).to.equal('Hybrid tracking is enabled for all websites.');

      // turn it back off, so the rest of the suite measures without it
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });
      await toggleHybridTrackingAndSave();

      expect((await hybridTrackingState()).checked).to.equal(false);
    });

    it('should turn hybrid tracking on for a single website only', async function() {
      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });

      expect((await hybridTrackingState()).checked).to.equal(false);

      await toggleHybridTrackingAndSave();

      expect(await page.evaluate(() => $('.hybridTrackingSaveNotifications .notification-success').length)).to.equal(1);

      // kept for that website after a reload, and still changeable there
      await page.reload();
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });

      let state = await hybridTrackingState();
      expect(state.checked).to.equal(true);
      expect(state.disabled).to.equal(false);
      expect(state.hasSaveButton).to.equal(true);
      expect(state.note).to.equal(null);

      // another website and the all websites scope are left off
      await page.goto('?module=PrivacyManager&action=compliance&idSite=2&complianceScope=site'
        + '&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });
      expect((await hybridTrackingState()).checked).to.equal(false);

      await page.goto('?module=PrivacyManager&action=compliance&idSite=1&period=day&date=yesterday');
      await page.waitForNetworkIdle();
      await page.waitForSelector('.hybridTracking .switch', { visible: true });
      expect((await hybridTrackingState()).checked).to.equal(false);
    });

    after(async function () {
      // a hybrid tracking test that failed part way would leave it on for later tests. The API
      // needs the feature flag, so this runs before the flag is removed
      try {
        for (const idSite of ['all', 1, 2]) {
          await testEnvironment.callApi('PrivacyManager.setConsentAwareAnalytics', { idSite, enabled: 0 });
        }
      } finally {
        // leave no config overrides or pending page state behind for later tests
        delete testEnvironment.configOverride.FeatureFlags;
        delete testEnvironment.configOverride.CnilPolicy;
        testEnvironment.save();
      }
    });
  });
