/*!
 * Matomo - free/libre analytics platform
 *
 * ManageGoals UI tests.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe("ManageGoals", function () {
    this.fixture = 'Piwik\\Tests\\Fixtures\\SomePageGoalVisitsWithConversions';

    const manageGoalsUrl = "?module=CoreHome&action=index&idSite=1&period=year&date=2009-01-01#?idSite=1&period=year&date=2009-01-01&category=Goals_Goals&subcategory=Goals_ManageGoals";
    const defaultViewport = { width: 1350, height: 768 };
    const smallerViewport = { width: 800, height: 900 };

    // A hash-only goto does not reload under Chrome 149; navigate away first to isolate tests.
    async function goToManageGoals() {
        await page.goto('about:blank');
        await page.goto(manageGoalsUrl);
        await page.waitForNetworkIdle();
    }

    async function fillField(selector, value) {
        await page.$eval(selector, (el) => {
            el.value = '';
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await page.type(selector, value);
    }

    async function createGoal({ goalName, goalDescription, goalPattern }) {
        await page.waitForSelector('#add-goal');
        await page.click('#add-goal');
        await page.waitForSelector('.addEditGoal', { visible: true });

        await fillField('#goal_name', goalName);
        await fillField('#goal_description', goalDescription);
        await fillField('#pattern', goalPattern);

        const saveButton = await page.waitForSelector('.addEditGoal .matomo-save-button .btn');
        await saveButton.click();
        await page.waitForNetworkIdle();
    }

    it("should show correct notification when creating a new goal", async function () {
        await goToManageGoals();

        const goalName = 'My name';
        const goalDescription = 'https://longurlwithlotsofthings.example.com/path/to/a/page?with=query&that=keeps_going';
        await createGoal({
          goalName,
          goalDescription,
          goalPattern: '/thank-you',
        });

        // We check that the created goal id is in the View Goal Report url
        const createdGoalId = await page.$eval(
          'div.manageGoals table.entityTable tbody tr:last-child td:first-child',
          (cell) => cell.textContent.trim()
        );
        const notificationText = await page.$eval(
          '.notification.notification-success .notification-body div',
          (el) => el.textContent.trim(),
        );
        const viewGoalLinkHref = await page.$eval(
          '.notification.notification-success a',
          (link) => link.getAttribute('href')
        );
        const expectedNotificationText = "Goal successfully created [View Goal Report]";
        expect(notificationText).to.equal(expectedNotificationText);
        expect(viewGoalLinkHref).to.include(`subcategory=${createdGoalId}`);
    });

    it("should block submission with an inline error when a required pattern is empty", async function () {
        await goToManageGoals();

        await page.waitForSelector('#add-goal');
        await page.click('#add-goal');
        await page.waitForSelector('.addEditGoal', { visible: true });

        // Provide a name but deliberately leave the required pattern field empty.
        await fillField('#goal_name', 'Goal without a pattern');

        const saveButton = await page.waitForSelector('.addEditGoal .matomo-save-button .btn');
        await saveButton.click();

        // The client-side guard shows an inline error and does not submit, so the edit form
        // stays open and no success notification appears.
        await page.waitForFunction(() => {
          const field = document.querySelector('#pattern');
          const wrapper = field && field.closest('.matomo-form-field');
          return !!(wrapper && wrapper.querySelector('.form-group__error-message'));
        });
        const errorText = await page.evaluate(() => document.querySelector('#pattern')
          .closest('.matomo-form-field')
          .querySelector('.form-group__error-message')
          .textContent.trim());
        expect(errorText).to.equal("Please specify a value for 'pattern'.");

        const successNotifications = await page.$$('.notification.notification-success');
        expect(successNotifications.length).to.equal(0);

        // Once a value is provided the inline error clears.
        await fillField('#pattern', '/thank-you');
        await page.waitForFunction(() => {
          const field = document.querySelector('#pattern');
          const wrapper = field && field.closest('.matomo-form-field');
          return !!wrapper && !wrapper.querySelector('.form-group__error-message');
        });
    });

    it("should only cancel the form when the cancel link itself is clicked", async function () {
        await goToManageGoals();

        await page.waitForSelector('#add-goal');
        await page.click('#add-goal');
        await page.waitForSelector('.addEditGoal', { visible: true });
        // Let the scroll to top that createGoal() defers via setTimeout run before scrolling to the row
        await page.evaluate(() => new Promise((resolve) => setTimeout(resolve)));

        const cancelRow = await page.waitForSelector('.addEditGoal .entityCancel', { visible: true });
        await cancelRow.evaluate((el) => el.scrollIntoView({ block: 'center' }));
        const rowBox = await cancelRow.boundingBox();
        const x = rowBox.x + rowBox.width - 5;
        const y = rowBox.y + rowBox.height / 2;
        expect(await page.evaluate((px, py) => document.elementFromPoint(px, py).className, x, y)).to.equal('entityCancel');
        await page.mouse.click(x, y);
        // Let Vue render any state change before checking the form is still open
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => resolve())));

        expect(await page.$eval('.addEditGoal', (el) => el.style.display !== 'none')).to.equal(true);

        await page.click('.addEditGoal .entityCancelLink');
        await page.waitForSelector('.addEditGoal', { hidden: true });
        await page.waitForSelector('#entityEditContainer', { visible: true });
    });

    it("should wrap a long description when creating a new goal", async function () {
        await goToManageGoals();

        await page.waitForSelector('#add-goal');
        await page.click('#add-goal');
        await page.waitForSelector('.addEditGoal', { visible: true });

        await fillField('#goal_name', 'My long description goal');
        await fillField(
          '#goal_description',
          'This is a deliberately long goal description that should wrap onto a new line when the textarea content becomes wider than the available field width.'
        );

        await page.$eval('#goal_description', (el) => {
            const formField = el.closest('.matomo-form-field');
            if (formField) {
                formField.setAttribute('data-test-goal-description', '1');
            }
        });

        expect(await page.screenshotSelector('[data-test-goal-description="1"]')).to.matchImage('description_wraps');

        await page.click('.entityCancelLink');
        await page.waitForNetworkIdle();
    });
  
    it("description and trigger with long words should wrap", async function () {
      await page.webpage.setViewport(smallerViewport);

      try {
        await goToManageGoals();
        await createGoal({
          goalName: 'Goal with wrapped trigger',
          goalDescription: 'https://longurlwithlotsofthings.example.com/path/to/a/page?with=query&that=keeps_going',
          goalPattern: '/asdasd/asdas/asdasd/asdas/asdasd/asdas/asdasd/asdas',
        });
        await page.waitForSelector('div.manageGoals #entityEditContainer .card-content');
        expect(await page.screenshotSelector('div.manageGoals #entityEditContainer .card-content'))
          .to.matchImage('manage_goals_mobile_table_contained');
      } finally {
        await page.webpage.setViewport(defaultViewport);
      }
    });

    it("should show the correct notification when editing the goal", async function () {
      await goToManageGoals();

      const goalEditButtonSelector = 'table.entityTable tbody tr:nth-last-child(1) button.icon-edit';
      await page.waitForSelector(goalEditButtonSelector, { visible: true });
      await page.click(goalEditButtonSelector);

      const updatedGoalName = 'My edited name';
      await fillField('#goal_name', updatedGoalName);

      const updateButton = await page.waitForSelector('.addEditGoal .matomo-save-button .btn');
      await updateButton.click();
      await page.waitForNetworkIdle();

      // We check that the edited goal id is in the View Goal Report url
      const editedGoalId = await page.$eval(
        'div.manageGoals table.entityTable tbody tr:last-child td:first-child',
        (cell) => cell.textContent.trim()
      );
      const viewGoalLinkHref = await page.$eval(
        '.notification.notification-success a',
        (link) => link.getAttribute('href')
      );
      const notificationText = await page.$eval(
        '.notification.notification-success .notification-body div',
        (el) => el.textContent.trim(),
      );
      const expectedNotificationText = "Goal successfully updated [View Goal Report]";
      expect(notificationText).to.equal(expectedNotificationText);
      expect(viewGoalLinkHref).to.include(`subcategory=${editedGoalId}`);
    });
});
