/*!
 * Matomo - free/libre analytics platform
 *
 * Survey banner UI tests.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe('SurveyBanner', function () {
  this.fixture = 'Piwik\\Plugins\\Feedback\\tests\\Fixtures\\SurveyBannerFixture';

  const url = '?module=CoreHome&action=index&idSite=1&period=day&date=2019-07-11&forceFeedbackTest=1';
  const settingsUrl = '?module=UsersManager&action=userSettings&idSite=1&period=day&date=2019-07-11';
  // campaigns only accept https survey URLs, and the reserved .example domain never resolves
  const surveyUrl = 'https://survey.example/';
  const surveyBanner = '.surveyBanner';
  const feedbackQuestionBanner = '.bannerHeader:not(.surveyBanner)';

  function campaignsOption(campaigns) {
    return JSON.stringify({
      refreshedAt: Math.floor(Date.now() / 1000),
      invitationIntervalMonths: 12,
      campaigns: campaigns.map((campaign) => ({
        enabled: true,
        endDate: '2099-12-31',
        surveyUrl,
        percentage: 100,
        ctaText: '',
        ...campaign,
      })),
    });
  }

  // logins are unique per run so that dismissals kept in a persisted fixture database do not leak in
  async function logInAs(access) {
    testEnvironment.idSitesViewAccess = access === 'view' ? [1] : [];
    testEnvironment.idSitesWriteAccess = access === 'write' ? [1] : [];
    testEnvironment.idSitesAdminAccess = access === 'admin' ? [1] : [];
    testEnvironment.fakeIdentity = `survey_${access}_${Date.now()}`;
    await testEnvironment.save();
  }

  async function openReportingPage() {
    await page.goto(url);
    await page.waitForSelector('#root', { visible: true });
    await page.waitForNetworkIdle();
  }

  before(async function () {
    testEnvironment.overrideConfig('General', 'enable_internet_features', '1');
    testEnvironment.optionsOverride = {
      'Feedback.surveyCampaigns': campaignsOption([
        { id: 'pg5759-a', bannerText: 'Tell us <b>how</b> Matomo works for you' },
      ]),
    };
    await logInAs('superuser');
  });

  after(async function () {
    delete testEnvironment.optionsOverride;
    delete testEnvironment.fakeIdentity;
    testEnvironment.idSitesViewAccess = [];
    testEnvironment.idSitesWriteAccess = [];
    testEnvironment.idSitesAdminAccess = [];
    await testEnvironment.save();
  });

  it('should show the banner with literal text and the default call to action', async function () {
    await openReportingPage();

    const banner = await page.waitForSelector(surveyBanner, { visible: true });
    expect(await page.$eval(`${surveyBanner} .surveyBanner__text`, (el) => el.textContent))
      .to.equal('Tell us <b>how</b> Matomo works for you');
    expect(await page.$(`${surveyBanner} .surveyBanner__text b`)).to.equal(null);
    expect(await page.$eval(`${surveyBanner} .surveyBanner__cta`, (el) => el.textContent.trim()))
      .to.equal('Go to Survey');
    expect(await banner.screenshot()).to.matchImage('banner');
  });

  it('should show the banner in dark mode', async function () {
    const themeMode = await page.evaluate(() => document.documentElement.getAttribute('data-theme-mode'));
    await page.evaluate(() => document.documentElement.setAttribute('data-theme-mode', 'dark'));
    try {
      const banner = await page.waitForSelector(surveyBanner, { visible: true });
      expect(await banner.screenshot()).to.matchImage('banner_dark');
    } finally {
      await page.evaluate((mode) => document.documentElement.setAttribute('data-theme-mode', mode), themeMode);
    }
  });

  it('should open the survey in a new tab without leaving Matomo', async function () {
    const cta = await page.$eval(`${surveyBanner} .surveyBanner__cta`, (el) => ({
      href: el.getAttribute('href'),
      target: el.getAttribute('target'),
      rel: el.getAttribute('rel'),
    }));
    expect(cta).to.deep.equal({ href: surveyUrl, target: '_blank', rel: 'noopener noreferrer' });
  });

  it('should hide the feedback question while the banner is shown', async function () {
    expect(await page.$(feedbackQuestionBanner)).to.equal(null);
  });

  it('should keep the banner visible on a small screen', async function () {
    const viewport = page.webpage.viewport();
    await page.webpage.setViewport({ ...viewport, width: 800 });
    try {
      expect(await page.waitForSelector(surveyBanner, { visible: true })).to.not.equal(null);
    } finally {
      await page.webpage.setViewport(viewport);
    }
  });

  it('should reach the call to action and the dismiss button with Tab', async function () {
    await page.focus(`${surveyBanner} .surveyBanner__cta`);
    expect(await page.evaluate(() => document.activeElement.classList.contains('surveyBanner__cta'))).to.equal(true);

    await page.keyboard.press('Tab');
    const focused = await page.evaluate(() => ({
      dismiss: document.activeElement.classList.contains('surveyBanner__dismiss'),
      label: document.activeElement.getAttribute('aria-label'),
    }));
    expect(focused).to.deep.equal({ dismiss: true, label: 'Dismiss survey invitation' });
  });

  it('should dismiss the banner with Enter on the dismiss button', async function () {
    await page.keyboard.press('Enter');
    await page.waitForSelector(surveyBanner, { hidden: true });
    await page.waitForNetworkIdle();
  });

  it('should keep the banner and the feedback question hidden during the cooldown', async function () {
    await openReportingPage();

    expect(await page.$(surveyBanner)).to.equal(null);
    expect(await page.$(feedbackQuestionBanner)).to.equal(null);
  });

  describe('when the call to action is clicked', function () {
    before(async function () {
      await logInAs('superuser');
    });

    it('should open the survey in a new tab and dismiss the banner', async function () {
      await openReportingPage();
      await page.waitForSelector(surveyBanner, { visible: true });

      const newTab = page.browserContext.waitForTarget(
        (target) => target.type() === 'page' && target !== page.target(),
      );
      await page.click(`${surveyBanner} .surveyBanner__cta`);
      const surveyPage = await (await newTab).page();
      await surveyPage.close();

      await page.waitForSelector(surveyBanner, { hidden: true });
      await page.waitForNetworkIdle();
      expect(page.url()).to.contain('module=CoreHome');

      await openReportingPage();
      expect(await page.$(surveyBanner)).to.equal(null);
    });
  });

  ['admin', 'write', 'view'].forEach((access) => {
    describe(`as a user with ${access} access`, function () {
      before(async function () {
        await logInAs(access);
      });

      it('should show the banner', async function () {
        await openReportingPage();
        await page.waitForSelector(surveyBanner, { visible: true });
      });
    });
  });

  describe('when survey invitations are turned off', function () {
    before(async function () {
      await logInAs('view');
    });

    it('should not show the banner after the personal setting is saved', async function () {
      await page.goto(settingsUrl);
      const checkbox = await page.waitForSelector('#showSurveyInvitations', { visible: true });
      expect(await checkbox.evaluate((el) => el.checked)).to.equal(true);

      await checkbox.evaluate((el) => el.click());
      const save = await page.jQuery('#FeedbackPluginSettings .pluginsSettingsSubmit');
      await save.evaluate((el) => el.click());
      await page.waitForNetworkIdle();

      await openReportingPage();
      expect(await page.$(surveyBanner)).to.equal(null);
    });

    it('should keep the setting off on a later visit', async function () {
      await page.goto(settingsUrl);
      const checkbox = await page.waitForSelector('#showSurveyInvitations', { visible: true });
      expect(await checkbox.evaluate((el) => el.checked)).to.equal(false);
    });

    it('should show the banner again once the setting is turned back on', async function () {
      const checkbox = await page.$('#showSurveyInvitations');
      await checkbox.evaluate((el) => el.click());
      const save = await page.jQuery('#FeedbackPluginSettings .pluginsSettingsSubmit');
      await save.evaluate((el) => el.click());
      await page.waitForNetworkIdle();

      await openReportingPage();
      await page.waitForSelector(surveyBanner, { visible: true });
    });
  });

  describe('with a long message and call to action', function () {
    before(async function () {
      testEnvironment.optionsOverride = {
        'Feedback.surveyCampaigns': campaignsOption([
          {
            id: 'pg5782-long',
            bannerText: 'We are researching how teams choose and use premium plugins in Matomo On-Premise. '
              + 'Your answers help us decide what to build next. The survey takes about 5 minutes.',
            ctaText: 'Take the five minute survey now',
          },
        ]),
      };
      await logInAs('superuser');
    });

    it('should wrap the message beside the call to action', async function () {
      await openReportingPage();

      const banner = await page.waitForSelector(surveyBanner, { visible: true });
      expect(await banner.screenshot()).to.matchImage({ imageName: 'banner_long', prefix: 'SurveyBanner' });
    });

    it('should keep the call to action to half the row just above the small screen width', async function () {
      const viewport = page.webpage.viewport();
      await page.webpage.setViewport({ ...viewport, width: 640 });
      try {
        const banner = await page.waitForSelector(surveyBanner, { visible: true });
        const widths = await page.$eval(surveyBanner, (element) => ({
          content: element.querySelector('.surveyBanner__content').getBoundingClientRect().width,
          cta: element.querySelector('.surveyBanner__cta').getBoundingClientRect().width,
        }));
        expect(widths.cta).to.be.at.most(widths.content / 2);
        expect(await banner.screenshot()).to.matchImage({
          imageName: 'banner_long_medium_screen',
          prefix: 'SurveyBanner',
        });
      } finally {
        await page.webpage.setViewport(viewport);
      }
    });

    it('should stack the message and the call to action on a small screen', async function () {
      const viewport = page.webpage.viewport();
      await page.webpage.setViewport({ ...viewport, width: 560 });
      try {
        const banner = await page.waitForSelector(surveyBanner, { visible: true });
        expect(await banner.screenshot()).to.matchImage({
          imageName: 'banner_long_small_screen',
          prefix: 'SurveyBanner',
        });
      } finally {
        await page.webpage.setViewport(viewport);
      }
    });
  });

  describe('when no campaign is eligible', function () {
    before(async function () {
      testEnvironment.optionsOverride = {
        'Feedback.surveyCampaigns': campaignsOption([
          { id: 'pg5759-ended', bannerText: 'Ended survey', endDate: '2020-01-01' },
        ]),
      };
      await logInAs('superuser');
    });

    it('should not show the banner, and show the feedback question as before', async function () {
      await openReportingPage();
      expect(await page.$(surveyBanner)).to.equal(null);
      await page.waitForSelector(feedbackQuestionBanner, { visible: true });
    });
  });

  describe('as an anonymous user with view access', function () {
    before(async function () {
      await testEnvironment.callApi('UsersManager.setUserAccess', {
        userLogin: 'anonymous',
        access: 'view',
        idSites: [1],
      });
      delete testEnvironment.fakeIdentity;
      testEnvironment.testUseMockAuth = 0;
      await testEnvironment.save();
    });

    after(async function () {
      testEnvironment.testUseMockAuth = 1;
      await testEnvironment.save();
      await testEnvironment.callApi('UsersManager.setUserAccess', {
        userLogin: 'anonymous',
        access: 'noaccess',
        idSites: [1],
      });
    });

    it('should not show the banner', async function () {
      await openReportingPage();
      expect(await page.$(surveyBanner)).to.equal(null);
    });
  });
});
