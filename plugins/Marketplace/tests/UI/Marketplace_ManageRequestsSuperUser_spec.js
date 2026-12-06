/*!
 * Matomo - free/libre analytics platform
 *
 * A super user decides on the plugin requests of two users on Manage Requests.
 *
 * @link https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

const fs = require('fs');
const path = require('../../../../tests/lib/screenshot-testing/support/path');

describe('Marketplace_ManageRequestsSuperUser', function () {
  this.fixture = "Piwik\\Plugins\\Marketplace\\tests\\Fixtures\\SimpleFixtureTrackFewVisits";

  const manageRequestsUrl = '?module=Marketplace&action=manageRequests&idSite=1&period=day&date=yesterday';
  const requests = [
    ['jane.doe', 'We want to track our videos'],
    ['john.doe', ''],
  ];

  // a free plugin the mocked Marketplace offers for download, from the zip the PluginUpdate spec uploads
  const freePluginName = 'TestPluginUpdate';
  const freePluginPath = path.join(PIWIK_INCLUDE_PATH, '/plugins/', freePluginName);
  const freePluginRequester = 'free.requester';

  function removeFreePlugin() {
    fs.rmSync(freePluginPath, { recursive: true, force: true });
  }

  async function requestAs(login, method, pluginName, message) {
    testEnvironment.fakeIdentity = login;
    testEnvironment.idSitesViewAccess = [1];
    testEnvironment.save();

    await page.goto('?module=CoreHome&action=index&idSite=1&period=day&date=yesterday');
    await page.waitForNetworkIdle();
    await page.evaluate((apiMethod, name, text) => window.CoreHome.AjaxHelper.post(
      { module: 'API', method: apiMethod },
      { pluginName: name, message: text },
    ), method, pluginName, message);

    delete testEnvironment.fakeIdentity;
    delete testEnvironment.idSitesViewAccess;
    testEnvironment.save();
  }

  // the requests and decisions are made today, which the screenshots must not depend on
  async function fixDates() {
    await page.evaluate(() => {
      document.querySelectorAll('.manageRequestsSuperUser__date').forEach((cell) => {
        cell.textContent = '2026-11-05';
      });
    });
  }

  before(async function () {
    removeFreePlugin();

    testEnvironment.overrideConfig('General', 'enable_plugins_admin', '1');

    // a valid license key whose account licenses no plugin, so PaidPlugin1 is trial eligible
    testEnvironment.consumer = 'validLicenseNoPlugins';
    testEnvironment.mockMarketplaceApiService = 1;
    testEnvironment.save();

    for (const [login, message] of requests) {
      await requestAs(login, 'Marketplace.requestTrial', 'PaidPlugin1', message);
    }
  });

  after(async function () {
    removeFreePlugin();
    await testEnvironment.callApi('UsersManager.deleteUser', {
      userLogin: freePluginRequester,
      passwordConfirmation: superUserPassword,
    });

    delete testEnvironment.mockMarketplacePluginUpdate;
    delete testEnvironment.consumer;
    delete testEnvironment.mockMarketplaceApiService;

    // the requests leave PaidPlugin1 requested, which sibling specs sharing this fixture's data would show
    testEnvironment.optionsOverride = testEnvironment.optionsOverride || {};
    testEnvironment.optionsOverride['Marketplace.PluginTrialRequest.PaidPlugin1'] = '[]';
    testEnvironment.save();

    // optionsOverride is applied during proxy bootstrap; trigger one request
    await page.goto('?module=API&method=API.getMatomoVersion&format=json');
  });

  it('should list Manage Requests under Plugins for super users', async function () {
    await page.goto('?module=UsersManager&action=userSettings&idSite=1&period=day&date=yesterday');
    await page.waitForSelector('#secondNavBar .menuTab');

    const pluginsMenu = await page.evaluate(() => Array.from(document.querySelectorAll('#secondNavBar .menuTab'))
      .map((tab) => tab.textContent)
      .find((text) => text.trim().startsWith('Plugins')));
    expect(pluginsMenu).to.contain('Manage Requests');
  });

  it('should list the pending requests of each plugin', async function () {
    await page.goto(manageRequestsUrl);
    await page.waitForSelector('.manageRequestsSuperUser__row', { visible: true });

    const tab = await page.evaluate(() => document.querySelector('[data-tab="pending"]').textContent);
    expect(tab).to.equal('Pending (1)');

    await page.click('.manageRequestsSuperUser__toggle');
    await page.waitForSelector('.manageRequestsSuperUser__requesterRow', { visible: true });
    await page.waitForSelector('.manageRequestsSuperUser__requesterReveal:not(.manageRequestsSuperUser__requesterReveal--sliding)');

    const requesters = await page.evaluate(() => Array.from(
      document.querySelectorAll('.manageRequestsSuperUser__requesterRow'),
      (row) => row.textContent,
    ));
    expect(requesters).to.have.length(2);

    await page.evaluate(() => document.activeElement.blur());
    await fixDates();
    expect(await page.screenshotSelector('.manageRequestsSuperUser')).to.matchImage('pending');
  });

  it('should link the trial to the shop in a new tab', async function () {
    const link = await page.evaluate(() => {
      const startTrial = document.querySelector('.manageRequestsSuperUser__startTrial');
      return { href: startTrial.getAttribute('href'), target: startTrial.getAttribute('target') };
    });

    expect(link.href).to.match(/^https:\/\/plugins\.piwik\.org\/PaidPlugin1\?add-to-cart=/);
    expect(link.target).to.equal('_blank');
  });

  it('should stack each row button over Decline beside the admin menu at a smaller window', async function () {
    // the admin menu still shows at this width, leaving the table less room than the side-by-side layout needs
    await page.webpage.setViewport({ width: 1000, height: 768 });
    try {
      // the runner's own reset to 1350 is not awaited, and the page can report the old width just after setViewport
      await page.waitForFunction(() => window.innerWidth === 1000);
      const layout = await page.evaluate(() => {
        const scroll = document.querySelector('.manageRequestsSuperUser__tableScroll');
        return {
          menuShows: document.querySelector('#secondNavBar').getBoundingClientRect().width > 0,
          flexDirection: getComputedStyle(document.querySelector('.manageRequestsSuperUser__actionList')).flexDirection,
          scrolls: scroll.scrollWidth > scroll.clientWidth,
        };
      });

      const diag = await page.evaluate(() => {
        const scroll = document.querySelector('.manageRequestsSuperUser__tableScroll');
        const list = document.querySelector('.manageRequestsSuperUser__actionList');
        const cs = getComputedStyle(scroll);
        let containerRules = 0;
        for (const sheet of document.styleSheets) {
          try { for (const r of sheet.cssRules) { if (r.cssText && r.cssText.indexOf('@container manageRequestsTable') === 0) { containerRules++; } } } catch (e) {}
        }
        const chain = [];
        for (let el = scroll; el && el !== document.body; el = el.parentElement) {
          chain.push(`${el.tagName}.${String(el.className).split(' ').join('.')} w=${Math.round(el.getBoundingClientRect().width)} d=${getComputedStyle(el).display}`);
        }
        const pageWrapWidth = document.querySelector('.pageWrap').getBoundingClientRect().width;
        const wide = [];
        for (const el of document.querySelectorAll('.admin *')) {
          const w = el.getBoundingClientRect().width;
          if (w > pageWrapWidth && wide.length < 15) {
            wide.push(`${el.tagName}.${String(el.className).split(' ').join('.')} w=${Math.round(w)} text=${(el.textContent || '').trim().slice(0, 60)}`);
          }
        }
        return {
          wide, date: new Date().toString(),
          innerWidth: window.innerWidth, docScrollWidth: document.documentElement.scrollWidth,
          scrollWidth: scroll.getBoundingClientRect().width, containerType: cs.containerType, containerName: cs.containerName,
          containerRules, table: list.closest('table').className, chain,
        };
      });
      console.log('DIAG ' + JSON.stringify(diag));
      const diag2 = await page.evaluate(() => {
        const admin = document.querySelector('.admin');
        const w = (el) => Math.round(el.getBoundingClientRect().width);
        const flex = () => getComputedStyle(document.querySelector('.manageRequestsSuperUser__actionList')).flexDirection;
        const sized = (el, value) => {
          const old = el.style.width;
          el.style.width = value;
          const result = w(el);
          el.style.width = old;
          return result;
        };
        const before = { admin: w(admin), flex: flex() };
        const adminMin = sized(admin, 'min-content');
        const adminMax = sized(admin, 'max-content');
        const mins = [];
        const scroll = document.querySelector('.manageRequestsSuperUser__tableScroll');
        for (const el of admin.querySelectorAll('*')) {
          if (scroll.contains(el) && el !== scroll) {
            continue;
          }
          mins.push({ el: `${el.tagName}.${String(el.className).split(' ').join('.')}`, min: sized(el, 'min-content'), ws: getComputedStyle(el).whiteSpace, text: (el.textContent || '').trim().slice(0, 40) });
        }
        mins.sort((a, b) => b.min - a.min);
        admin.style.display = 'none';
        void admin.offsetWidth;
        admin.style.display = '';
        const afterReflow = { admin: w(admin), flex: flex(), docScrollWidth: document.documentElement.scrollWidth };
        return { before, adminMin, adminMax, topMins: mins.slice(0, 8), afterReflow };
      });
      console.log('DIAG2 ' + JSON.stringify(diag2));
      const fresh = await page.webpage.browserContext().newPage();
      try {
        await fresh.setViewport({ width: 1000, height: 768 });
        await fresh.goto(page.webpage.url(), { waitUntil: 'networkidle0' });
        await fresh.waitForSelector('.manageRequestsSuperUser__actionList');
        const freshLayout = await fresh.evaluate(() => ({
          innerWidth: window.innerWidth,
          admin: Math.round(document.querySelector('.admin').getBoundingClientRect().width),
          scroll: Math.round(document.querySelector('.manageRequestsSuperUser__tableScroll').getBoundingClientRect().width),
          flex: getComputedStyle(document.querySelector('.manageRequestsSuperUser__actionList')).flexDirection,
          docScrollWidth: document.documentElement.scrollWidth,
        }));
        console.log('DIAG3 ' + JSON.stringify(freshLayout));
      } catch (e) {
        console.log('DIAG3 error ' + e.message);
      } finally {
        await fresh.close();
      }
      expect(layout.menuShows).to.equal(true);
      expect(layout.flexDirection).to.equal('column-reverse');
      expect(layout.scrolls).to.equal(false);
    } finally {
      await page.webpage.setViewport({ width: 1350, height: 768 });
      await page.waitForFunction(() => window.innerWidth === 1350);
    }
  });

  it('should ask for confirmation and an optional message before declining', async function () {
    await page.click('.manageRequestsSuperUser__decline');
    await page.waitForSelector('.modal.open', { visible: true });
    // the modal is done opening once it has put the focus in the message box
    await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'declineRequestNote');

    const text = await page.evaluate(() => document.querySelector('.modal.open').textContent);
    expect(text).to.contain('Decline request?');
    expect(text).to.contain('2 users requested this plugin.');

    // fixed in place, so captured on its own rather than by its position on the page
    expect(await (await page.$('.modal.open')).screenshot()).to.matchImage('decline_dialog');

    await page.type('.modal.open textarea', 'We have no budget for it this year');
  });

  it('should report how many users were told, and empty the Pending tab', async function () {
    await (await page.jQuery('.modal.open .modal-footer a:contains(Decline request):visible')).click();
    await page.waitForSelector('.modal.open', { hidden: true });
    await page.waitForSelector('.notification-success', { visible: true });

    const notification = await page.evaluate(() => document.querySelector('.notification-success').textContent);
    expect(notification).to.contain('Request declined for 2 users. They\'ll be notified by email.');

    await page.waitForSelector('.manageRequestsSuperUser__empty', { visible: true });
    const tab = await page.evaluate(() => document.querySelector('[data-tab="pending"]').textContent);
    expect(tab).to.equal('Pending (0)');
  });

  it('should list the decision in History', async function () {
    await page.click('[data-tab="history"]');
    await page.waitForSelector('.manageRequestsSuperUser__decision', { visible: true });

    const decision = await page.evaluate(() => document.querySelector('.manageRequestsSuperUser__decision').textContent);
    expect(decision).to.contain('Declined');
    expect(decision).to.contain('We have no budget for it this year');

    await page.evaluate(() => document.activeElement.blur());
    await fixDates();
    expect(await page.screenshotSelector('.manageRequestsSuperUser')).to.matchImage('history');
  });

  it('should install a requested free plugin, approve its request and say who was told', async function () {
    testEnvironment.mockMarketplacePluginUpdate = {
      name: freePluginName,
      version: '1.0.0',
      zip: `plugins/CorePluginsAdmin/tests/resources/${freePluginName}-1.0.0.zip`,
    };
    testEnvironment.save();

    // only requesters with an account are emailed, and so counted
    await testEnvironment.callApi('UsersManager.addUser', {
      userLogin: freePluginRequester,
      password: 'requester-password-1',
      email: 'free.requester@example.com',
      passwordConfirmation: superUserPassword,
    });
    await requestAs(freePluginRequester, 'Marketplace.requestInstall', freePluginName, '');

    await page.goto(manageRequestsUrl);
    const approveAndInstall = `.manageRequestsSuperUser__row[data-plugin="${freePluginName}"] .manageRequestsSuperUser__approveAndInstall`;
    await page.waitForSelector(approveAndInstall, { visible: true });

    await Promise.all([
      page.waitForNavigation(),
      page.click(approveAndInstall),
    ]);

    // installing asks for the password unless it was confirmed in the last 15 minutes
    if (await page.$('#confirm_password_form')) {
      await page.type('#login_form_password', superUserPassword);
      await Promise.all([
        page.waitForNavigation(),
        page.click('#login_form_submit'),
      ]);
    }

    await page.waitForSelector('.notification-success', { visible: true });
    const notification = await page.evaluate(() => document.querySelector('.notification-success').textContent);
    expect(notification).to.contain(`${freePluginName} installed. 1 user notified by email.`);

    await page.waitForSelector('.manageRequestsSuperUser__empty', { visible: true });

    await page.click('[data-tab="history"]');
    await page.waitForSelector('.manageRequestsSuperUser__decision', { visible: true });
    const decision = await page.evaluate(() => document.querySelector('.manageRequestsSuperUser__decision').textContent);
    expect(decision).to.contain(freePluginName);
    expect(decision).to.contain('Approved');
  });
});
