/*!
 * Matomo - free/libre analytics platform
 *
 * Screenshot tests of the comments thread. The thread is mounted on an ordinary page, the way a plugin embeds it, and
 * only the thread (or the element under test) is captured.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe('Comments', function () {
  this.fixture = 'Piwik\\Plugins\\Comments\\tests\\Fixtures\\CommentsUiFixture';

  const pageUrl = '?module=UsersManager&action=userSettings&idSite=1&period=day&date=2026-05-06';

  async function mountThread(referenceId, hash = '') {
    await page.emulateMediaFeatures([{ name: 'prefers-reduced-motion', value: 'reduce' }]);
    await page.goto(pageUrl + hash);
    await page.waitForNetworkIdle();
    await page.evaluate((id) => {
      const host = document.createElement('div');
      host.id = 'commentsHost';
      host.style.width = '960px';
      host.style.padding = '16px';
      host.style.boxSizing = 'border-box';
      document.body.prepend(host);
      document.body.classList.add('uiTest');
      const app = window.CoreHome.createVueApp({
        render: () => window.Vue.h(window.Comments.CommentThread, {
          siteId: 1,
          referenceType: 'testobject',
          referenceId: id,
          embedDefaults: { period: 'day', date: '2026-05-06', segment: '' },
        }),
      });
      app.mount('#commentsHost');
    }, referenceId);
    await page.waitForSelector('.commentThread__count');
    await page.waitForNetworkIdle();
    // embeds load once visible: show them all, then wait for their data and sparkline images
    await page.evaluate(() => document.querySelectorAll('.commentEmbed').forEach((el) => el.scrollIntoView()));
    await page.waitForFunction(() => !document.querySelector('.commentEmbed__loading'));
    await page.waitForFunction(() => Array.from(document.querySelectorAll('.commentThread img')).every((img) => img.complete));
    await page.waitForNetworkIdle();
    await page.evaluate(() => window.scrollTo(0, 0));
  }

  // the sparkline image renders a few pixels differently between runs: the KPI test captures it on its own
  // (a style rule: the image's own style binding would undo an inline style when it re-renders)
  async function hideSparklines() {
    await page.evaluate(() => {
      const style = document.createElement('style');
      style.textContent = '.commentThread__list .commentEmbed__sparkline { visibility: hidden !important; }';
      document.head.appendChild(style);
    });
  }

  async function capture(selector) {
    await page.mouse.move(-10, -10);
    await page.evaluate(() => document.activeElement && document.activeElement.blur && document.activeElement.blur());
    const element = await page.$(selector);
    return element.screenshot();
  }

  afterEach(function () {
    delete testEnvironment.idSitesViewAccess;
    delete testEnvironment.fakeIdentity;
    if (testEnvironment.configOverride) {
      delete testEnvironment.configOverride.Comments;
    }
    testEnvironment.save();
  });

  it('shows the empty state', async function () {
    await mountThread('obj-empty');

    expect(await page.$eval('.commentThread__empty', (el) => el.textContent.trim()))
      .to.equal('No comments yet. Start the discussion — mention a teammate with @ or attach a report.');
    expect(await page.$eval('.commentComposer__submit', (el) => el.disabled)).to.equal(true);
    expect(await capture('.commentThread')).to.matchImage('empty');
  });

  it('shows a thread with replies, reactions, an edited and a deleted comment', async function () {
    await mountThread('obj-1');
    await page.waitForSelector('.commentEmbed__dataTable table.dataTable');

    expect(await page.$$eval('.commentItem--reply', (els) => els.length)).to.equal(3);
    expect(await page.$eval('.commentItem--deleted .commentItem__deletedText', (el) => el.textContent.trim()))
      .to.equal('This comment was deleted');
    expect(await page.$$eval('.commentItem__edited', (els) => els.length)).to.equal(1);
    expect(await page.$eval('.commentItem__reaction', (el) => el.textContent.replace(/\s+/g, ''))).to.equal('👍2');
    expect(await page.$eval('.commentThread__count', (el) => el.textContent.trim())).to.equal('6');

    await hideSparklines();
    expect(await capture('.commentThread__list')).to.matchImage('thread');
  });

  it('offers delete in the more menu', async function () {
    await mountThread('obj-1');
    const own = '.commentThread__list > li:nth-child(3) > .commentItem';
    await page.click(`${own} .commentItem__moreToggle`);
    await page.waitForSelector(`${own} .commentItem__delete`);

    expect(await page.$eval(`${own} .commentItem__delete`, (el) => el.textContent.trim())).to.equal('Delete');
    expect(await page.$eval(`${own} .commentItem__moreToggle`, (el) => el.getAttribute('aria-expanded'))).to.equal('true');
    const comment = await page.$(own);
    expect(await comment.screenshot()).to.matchImage('more_menu');
  });

  it('shows a KPI embed', async function () {
    await mountThread('obj-1');
    await page.waitForSelector('.commentEmbed--kpi .commentEmbed__value');
    await page.waitForNetworkIdle();

    expect(await page.$eval('.commentEmbed--kpi .commentEmbed__value', (el) => el.textContent.trim())).to.equal('13');
    expect(await capture('.commentEmbed--kpi:not(.commentEmbed--unavailable)')).to.matchImage('embed_kpi');
  });

  it('shows a table embed', async function () {
    await mountThread('obj-1');
    await page.waitForSelector('.commentEmbed__dataTable table.dataTable');

    expect(await page.$$eval('.commentEmbed__dataTable tbody tr:not(.nodata)', (els) => els.length)).to.equal(3);
    expect(await capture('.commentEmbed--table')).to.matchImage('embed_table');
  });

  it('shows an unavailable embed without breaking the comment', async function () {
    await mountThread('obj-1');
    await page.waitForSelector('.commentEmbed--unavailable');

    expect(await page.$eval('.commentEmbed--unavailable', (el) => el.textContent.trim()))
      .to.equal('This report is not available.');
    expect(await capture('.commentEmbed--unavailable')).to.matchImage('embed_unavailable');
  });

  it('opens the mention suggestions in the composer', async function () {
    await mountThread('obj-1');
    await page.focus('.commentThread__composer .commentComposer__textarea');
    await page.keyboard.type('Thanks @an');
    await page.waitForSelector('.commentComposer__suggestion');
    await page.waitForTimeout(300);
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowUp');

    expect(await page.$$eval('.commentComposer__suggestion', (els) => els.map((el) => el.textContent.trim())))
      .to.deep.equal(['ASanna.schmidt']);
    const composer = await page.$('.commentThread__composer');
    expect(await composer.screenshot()).to.matchImage('composer_mention');

    await page.keyboard.press('Enter');
    expect(await page.$eval('.commentThread__composer .commentComposer__textarea', (el) => el.value))
      .to.equal('Thanks @anna.schmidt ');
    expect(await page.$eval('.commentThread__composer .commentComposer__mention', (el) => el.textContent))
      .to.equal('@anna.schmidt');
  });

  it('opens the report picker', async function () {
    await mountThread('obj-1');
    await page.click('.commentThread__composer .commentComposer__attach');
    await page.waitForSelector('.reportPicker__choose');
    await page.type('.reportPicker__search input', 'page titles');
    await page.waitForTimeout(300);

    const composer = await page.$('.commentThread__composer');
    expect(await composer.screenshot()).to.matchImage('report_picker');

    await page.click('.reportPicker__choose');
    await page.waitForSelector('.reportPicker__limit input.select-dropdown');
    // the live preview of the report being configured
    await page.waitForSelector('.reportPicker__preview .commentEmbed__dataTable table.dataTable');
    await page.waitForNetworkIdle();
    await page.waitForTimeout(300);
    expect(await page.$$eval('.reportPicker__preview tbody tr:not(.nodata)', (els) => els.length)).to.equal(4);
    expect(await page.$eval('.reportPicker__limit input.select-dropdown', (el) => el.value)).to.equal('5');
    // what previewed can be attached
    expect(await page.$eval('.reportPicker__attach', (el) => el.disabled)).to.equal(false);
    expect(await composer.screenshot()).to.matchImage('report_picker_table');
  });

  it('shows the rate limit inline and keeps the reply being written', async function () {
    // one comment allowed in a window that covers the fixture's comments: the next one is over the limit
    testEnvironment.overrideConfig('Comments', {
      rate_limit_burst_comments: 1,
      rate_limit_burst_seconds: 100000000,
      rate_limit_daily_comments: 0,
      rate_limit_daily_seconds: 86400,
    });
    testEnvironment.save();

    await mountThread('obj-1');
    await page.click('.commentThread__list > li:first-child .commentItem__reply');
    await page.waitForSelector('.commentThread__replyComposer textarea');
    await page.type('.commentThread__replyComposer textarea', 'A reply that must not get lost');
    await page.click('.commentThread__replyComposer .commentComposer__submit');
    await page.waitForSelector('.commentThread__replyComposer .commentComposer__error');

    expect(await page.$eval('.commentThread__replyComposer .commentComposer__error', (el) => el.textContent.trim()))
      .to.equal("You've posted a lot of comments in a short time. Please wait a few minutes and try again.");
    expect(await page.$eval('.commentThread__replyComposer textarea', (el) => el.value)).to.contain('A reply that must not get lost');
    expect(await capture('.commentThread__replyComposer')).to.matchImage('rate_limit');
  });

  it('shows the global limit inline and keeps the comment being written', async function () {
    // one comment on this Matomo in a window that covers the fixture's comments: the next one is over the limit
    testEnvironment.overrideConfig('Comments', {
      rate_limit_burst_comments: 0,
      rate_limit_daily_comments: 0,
      rate_limit_global_burst_comments: 1,
      rate_limit_global_burst_seconds: 100000000,
      rate_limit_global_daily_comments: 0,
    });
    testEnvironment.save();

    await mountThread('obj-1');
    await page.type('.commentThread__composer textarea', 'A comment that must not get lost');
    await page.click('.commentThread__composer .commentComposer__submit');
    await page.waitForSelector('.commentThread__composer .commentComposer__error');

    expect(await page.$eval('.commentThread__composer .commentComposer__error', (el) => el.textContent.trim()))
      .to.equal('Too many comments are being posted on this Matomo right now. Please try again in a few minutes.');
    expect(await page.$eval('.commentThread__composer textarea', (el) => el.value)).to.equal('A comment that must not get lost');
    expect(await capture('.commentThread__composer')).to.matchImage('global_limit');
  });

  it('stops suggesting people at the mention cap', async function () {
    await mountThread('obj-empty');
    const textarea = '.commentThread__composer textarea';
    for (let i = 1; i <= 20; i += 1) {
      const login = `member${i < 10 ? '0' : ''}${i}`;
      await page.type(textarea, `@${login}`);
      await page.waitForFunction((expected) => {
        const active = document.querySelector('.commentThread__composer .commentComposer__suggestion--active');
        return active && active.textContent.includes(expected);
      }, {}, login);
      await page.keyboard.press('Enter');
    }
    await page.type(textarea, '@mem');
    await page.waitForSelector('.commentThread__composer .commentComposer__mentionLimit');

    expect(await page.$eval('.commentThread__composer .commentComposer__mentionLimit', (el) => el.textContent.trim()))
      .to.equal('You can mention at most 20 people in one comment.');
    expect(await page.$$eval('.commentThread__composer .commentComposer__suggestion', (els) => els.length)).to.equal(0);
    await page.mouse.move(-10, -10);
    const composer = await page.$('.commentThread__composer');
    expect(await composer.screenshot()).to.matchImage('mention_cap');
  });

  it('says in edit mode that added mentions do not notify', async function () {
    await mountThread('obj-1');
    const own = '.commentThread__list > li:nth-child(3) > .commentItem';
    await page.click(`${own} .commentItem__edit`);
    await page.waitForSelector(`${own} .commentItem__editor .commentComposer__editHint`);

    expect(await page.$eval(`${own} .commentComposer__editHint`, (el) => el.textContent.trim()))
      .to.equal("Mentions added while editing don't send a notification. Post a reply to notify someone.");
    // only while editing: the composers for new comments don't show it
    expect(await page.$$eval('.commentThread__composer .commentComposer__editHint', (els) => els.length)).to.equal(0);
    expect(await capture(`${own} .commentItem__editor`)).to.matchImage('edit_mention_hint');
  });

  it('explains that a report cannot be attached for more than a year', async function () {
    await mountThread('obj-1');
    await page.click('.commentThread__composer .commentComposer__attach');
    await page.waitForSelector('.reportPicker__choose');
    await page.type('.reportPicker__search input', 'visits overview');
    await page.waitForTimeout(300);
    await page.click('.reportPicker__choose');
    await page.waitForSelector('.reportPicker__preview .commentEmbed__value');
    await page.click('.reportPicker .embedPeriodSelector .title');
    await page.evaluate(() => {
      Array.from(document.querySelectorAll('.reportPicker .embedPeriodSelector__period'))
        .find((el) => el.textContent.trim() === 'Date range').querySelector('input').click();
    });
    await page.waitForSelector('.reportPicker #inputCalendarFrom');
    const before = await page.$eval('.reportPicker .embedPeriodSelector .title', (el) => el.textContent.trim());
    await page.click('.reportPicker #inputCalendarFrom', { clickCount: 3 });
    await page.type('.reportPicker #inputCalendarFrom', '2024-01-01');
    await page.waitForSelector('.embedPeriodSelector__rangeError');

    expect(await page.$eval('.embedPeriodSelector__rangeError', (el) => el.textContent.trim()))
      .to.equal('A report can be attached for a date range of at most 366 days. Please choose a shorter range.');
    // not applied
    expect(await page.$eval('.reportPicker .embedPeriodSelector .title', (el) => el.textContent.trim())).to.equal(before);
    await page.mouse.move(-10, -10);
    await page.waitForTimeout(200);
    const dropdown = await page.$('.reportPicker .embedPeriodSelector__dropdown');
    expect(await dropdown.screenshot()).to.matchImage('range_cap');
  });

  it('keeps what is being typed when the list is sorted again', async function () {
    await mountThread('obj-1');
    await page.type('.commentThread__composer textarea', 'A draft that must survive');
    await page.click('.commentThread__list > li:first-child .commentItem__reply');
    await page.waitForSelector('.commentThread__replyComposer textarea');
    await page.type('.commentThread__replyComposer textarea', ' and a reply draft');

    await page.click('.commentThread__sort input.select-dropdown');
    await page.waitForSelector('.commentThread__sort li span');
    await page.evaluate(() => {
      Array.from(document.querySelectorAll('.commentThread__sort li span'))
        .find((el) => el.textContent.trim() === 'Newest first').click();
    });
    await page.waitForFunction(() => document.querySelector('.commentThread__list > li:first-child .commentItem').id === 'comment-7');
    await page.waitForNetworkIdle();

    expect(await page.$eval('.commentThread__composer textarea', (el) => el.value)).to.equal('A draft that must survive');
    expect(await page.$eval('.commentThread__replyComposer textarea', (el) => el.value)).to.contain('and a reply draft');
  });

  it('scrolls to and highlights a linked reply', async function () {
    await mountThread('obj-1', '#comment-5');
    // focused (and highlighted for a few seconds) once its page is loaded
    await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'comment-5');

    expect(await page.$eval('#comment-5', (el) => el.textContent)).to.contain('Keeping my reply for context.');
  });

  it('shows no edit or delete on the comments of others to a view user', async function () {
    testEnvironment.idSitesViewAccess = [1];
    testEnvironment.fakeIdentity = 'viewer';
    testEnvironment.save();

    await mountThread('obj-1');
    await page.waitForSelector('.commentEmbed__dataTable table.dataTable');

    expect(await page.$$eval('.commentItem__edit', (els) => els.length)).to.equal(0);
    expect(await page.$$eval('.commentItem__moreToggle', (els) => els.length)).to.equal(0);
    expect(await page.$$eval('.commentItem__reply', (els) => els.length)).to.be.above(0);
    await hideSparklines();
    expect(await capture('.commentThread__list')).to.matchImage('view_user');
  });

  it('adds a reaction to a comment that has replies', async function () {
    await mountThread('obj-1');
    const actions = '.commentThread__list > li:first-child > .commentItem > .commentItem__body > .commentItem__actions';
    await page.click(`${actions} .commentItem__addReaction`);
    await page.waitForSelector(`${actions} .commentItem__reactionOption`);
    await page.click(`${actions} .commentItem__reactionOption:nth-child(4)`);
    await page.waitForFunction((sel) => document.querySelectorAll(`${sel} .commentItem__reaction`).length === 3, {}, actions);

    expect(await page.$$eval(`${actions} .commentItem__reaction`, (els) => els.map((el) => el.textContent.replace(/\s+/g, ''))))
      .to.deep.equal(['👍2', '😄1', '🎉1']);

    // undo, so the fixture stays as it was
    await page.click(`${actions} .commentItem__reaction:last-child`);
    await page.waitForFunction((sel) => document.querySelectorAll(`${sel} .commentItem__reaction`).length === 2, {}, actions);
  });
});
