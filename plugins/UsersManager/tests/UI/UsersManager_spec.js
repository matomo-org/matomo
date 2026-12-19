/*!
 * Matomo - free/libre analytics platform
 *
 * UsersManager screenshot tests.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe("UsersManager", function () {
    this.fixture = "Piwik\\Plugins\\UsersManager\\tests\\Fixtures\\ManyUsers";

    var url = "?module=UsersManager&action=index";

    async function getVisibleSiteRoles() {
        await page.waitForFunction(() => !$('.userPermissionsEdit').hasClass('loading'));
        await page.waitForSelector('#sitesForPermission tbody tr:not(.select-all-row)', { visible: true });

        return page.evaluate(() => {
            const roles = {};

            $('#sitesForPermission tbody tr').not('.select-all-row').each(function () {
                const siteName = $(this).find('td:eq(1) span').text().trim();
                const role = $(this).find('.role-select select').val();

                if (siteName) {
                    roles[siteName] = role;
                }
            });

            return roles;
        });
    }

    // Fill and confirm the open password-confirmation modal. #currentUserPassword is duplicated across
    // modals and page.type of the special-char password is unreliable on CI, so set the value on the
    // visible field and dispatch input/change so the Vue model updates.
    async function confirmOpenPasswordModal() {
        await page.evaluate((pw) => {
            const fields = Array.from(document.querySelectorAll('.confirm-password-modal.open #currentUserPassword'));
            const field = fields.find((f) => f.offsetParent !== null) || fields[0];
            if (field) {
                field.value = pw;
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }, superUserPassword);
        await page.waitForTimeout(250);
        await (await page.jQuery('.confirm-password-modal.open .confirm-password-btn:visible')).click();
    }

    // The "give access to all websites" Materialize select can reflow to a slightly taller height
    // after render, shifting the site table below it and flaking permissions captures. Wait for that
    // header's height to stop changing before capturing.
    async function waitForAccessHeaderSettled() {
        await page.evaluate(() => { window.__accHdrHeight = -1; });
        await page.waitForFunction(() => {
            const el = document.querySelector('.userPermissionsEdit .to-all-websites');
            if (!el) {
                return false;
            }
            const h = Math.round(el.getBoundingClientRect().height);
            if (window.__accHdrHeight === h) {
                return true;
            }
            window.__accHdrHeight = h;
            return false;
        }, { polling: 200 });
    }

    before(async function() {
        await page.webpage.setViewport({
            width: 1250,
            height: 768
        });
    });

    after(async () => {
        try {
            await testEnvironment.callApi('UsersManager.deleteUser', {
                userLogin: '000newuser',
            });
        } catch (err) {
            // ignore
        }
    });

    it('should display the manage users page correctly', async function () {
        await page.goto(url);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('load');
    });

    it('should show password confirmation when signing out a single user', async function () {
        await (await page.jQuery('.signoutuser:eq(0)')).click();
        const modal = await page.waitForSelector('.modal.open', { visible: true });
        await page.focus('.modal.open #currentUserPassword');
        await page.waitForTimeout(250);
        expect(await modal.screenshot()).to.matchImage({
            imageName: 'signout_single_confirm',
            comparisonThreshold: 0.025
        });
    });

    it('should show signout success notification when confirmed sign out', async function () {
        await page.type('.modal.open #currentUserPassword', superUserPassword);
        await page.waitForTimeout(250);
        await (await page.jQuery('.confirm-password-modal .confirm-password-btn:visible')).click();
        await page.waitForTimeout(250);
        expect(await page.screenshotSelector('.notification-success')).to.matchImage({
            imageName: 'signout_single_confirmed',
            comparisonThreshold: 0.025
        });
    });

    it('should change the results page when next is clicked', async function () {
        await (await page.jQuery('.notification-success .close')).click();
        await page.waitForTimeout(250);
        await page.click('.usersListPagination .btn.next');
        await page.mouse.move(-10, -10);
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('next_click');
    });

    it('should filter by username and access level when the inputs are filled', async function () {
        await page.evaluate(function () {
            $('select[name=access-level-filter]').val('string:view').change();
            $('#user-text-filter').val('ight').change();
            $('select[name=status-level-filter]').val('string:pending').change();

        });
        await page.waitForNetworkIdle();
        await page.waitForTimeout(1000); // wait for rendering

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('filters');
    });

    it('should display access for a different site when the roles for select is changed', async function () {
        // remove access filter
        await page.evaluate(function () {
            $('select[name=access-level-filter]').val('string:').change();
            $('select[name=status-level-filter]').val('string:').change();
        });

        await page.evaluate(() => $('th.role_header .siteSelector a.title').click());
        await page.waitForNetworkIdle();
        await page.waitForSelector('.siteSelector .mtm-dropdownPanel__menu a');
        await page.evaluate(function () {
            $('.siteSelector .mtm-dropdownPanel__menu a:contains(relentless)').click();
        });
        await page.waitForNetworkIdle();
        await page.waitForTimeout(500);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('role_for');
    });

    it('should select rows when individual row select is clicked', async function () {
        await (await page.jQuery('td.select-cell input:eq(0) + span', { waitFor: true })).click();
        await (await page.jQuery('td.select-cell input:eq(3) + span', { waitFor: true })).click();
        await (await page.jQuery('td.select-cell input:eq(8) + span', { waitFor: true })).click();
        await page.mouse.move(0, 0);
        await page.waitForTimeout(500); // for checkbox animations

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('rows_selected');
    });

    it('should select all rows when all row select is clicked', async function () {
        await page.click('th.select-cell input + span');
        await page.mouse.move(0, 0);
        await page.waitForTimeout(500); // for checkbox animations

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('all_rows_selected');
    });

    it('should select all rows in search when link in table is clicked', async function () {
        await page.click('.toggle-select-all-in-search');
        await page.mouse.move(0, 0);
        await page.waitForTimeout(100);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('all_rows_in_search');
    });

    it('should deselect all rows in search except for displayed rows when link in table is clicked again', async function () {
        await page.click('.toggle-select-all-in-search');
        await page.mouse.move(0, 0);
        await page.waitForTimeout(100);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('all_rows_deselected');
    });

    it('should show bulk action confirm when bulk change access option used', async function () {
        // remove filters
        await page.evaluate(function () {
            $('select[name=access-level-filter]').val('string:').change();
        });
        await page.waitForNetworkIdle();

        await page.click('th.select-cell input + span');
        await page.waitForTimeout(100);

        await page.click('.toggle-select-all-in-search'); // reselect all in search
        await page.waitForTimeout(100);

        await page.click('.bulk-actions.btn');
        await page.waitForSelector('#user-list-bulk-actions', { visible: true });
        // The access levels live in a submenu that only opens when the "Set Permission" entry is
        // hovered; hover it and wait for the option to become visible before clicking.
        await (await page.jQuery('a[data-target=bulk-set-access]', { waitFor: true })).hover();
        await page.waitForFunction("$('#bulk-set-access a:contains(Admin):visible').length > 0");
        await (await page.jQuery('#bulk-set-access a:contains(Admin):visible')).click();
        await page.waitForTimeout(350); // wait for animation

        await page.waitForSelector('.confirm-password-modal.open', { visible: true });
        expect(await (await page.$('.confirm-password-modal.open')).screenshot()).to.matchImage('bulk_set_access_confirm');
    });

    it('should change access for all rows in search when confirmed', async function () {
        await confirmOpenPasswordModal();
        await page.mouse.move(-10, -10);
        await page.waitForNetworkIdle();
        // Wait for the bulk change to apply and the list to refresh (selection cleared) before
        // capturing, otherwise the pre-change state is captured under the new headless Chrome.
        await page.waitForFunction(() => {
            const list = document.querySelector('.pagedUsersList');
            return list && !list.classList.contains('loading')
                && document.querySelectorAll('.pagedUsersList td.select-cell input:checked').length === 0;
        });
        await page.waitForTimeout(250);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('bulk_set_access');
    });

    it('should remove access to the currently selected site when the bulk remove access option is clicked', async function () {
        // The prior test's async list reload clears the row selection, so wait for it to settle first.
        await page.waitForNetworkIdle();
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        await page.click('th.select-cell input + span'); // select displayed rows
        // The trigger only opens its menu once rows are selected; wait for it to be enabled.
        await page.waitForSelector('.bulk-actions.btn:not(.disabled)', { visible: true });

        await page.click('.bulk-actions.btn');
        await page.waitForSelector('#user-list-bulk-actions', { visible: true });
        await (await page.jQuery('#user-list-bulk-actions a:contains(Remove Permissions):visible', { waitFor: true })).click();
        await (await page.jQuery('.change-user-role-confirm-modal .modal-close:not(.modal-no):visible', { waitFor: true })).click();
        await page.mouse.move(-10, -10);
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('bulk_remove_access');
    });

    it('should go back to first page when previous button is clicked', async function () {
        await page.click('.usersListPagination .btn.next');
        await page.waitForNetworkIdle();
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        await page.click('.usersListPagination .btn.next');
        await page.waitForNetworkIdle();
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        await page.click('.usersListPagination .btn.prev');
        await page.waitForNetworkIdle();

        await page.mouse.move(-10, -10);
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        // Tolerate sub-pixel rasterisation noise on this user-table view under the new headless Chrome.
        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'previous',
            comparisonThreshold: 0.025,
        });
    });

    it('should show password confirmation when deleting a single user', async function () {
        await (await page.jQuery('.deleteuser:eq(0)')).click();
        const modal = await page.waitForSelector('.modal.open', { visible: true });
        await page.focus('.modal.open #currentUserPassword');
        await page.waitForTimeout(250);
        expect(await modal.screenshot()).to.matchImage({
          imageName: 'delete_single_confirm',
          comparisonThreshold: 0.025
        });
    });

  it('should hide the confirmation dialog when cancel is clicked and remove the password if one was entered', async function () {
      await page.type('.modal.open #currentUserPassword', superUserPassword);
      await page.waitForTimeout(250);
      await (await page.jQuery('.confirm-password-modal .modal-close.modal-no:visible')).click();
      await page.waitForTimeout(250);

      const concatenatedText = await page.evaluate(function() {
          let text = '';
          $('#currentUserPassword').each(function() {
              text += $(this).text();
          });
          return text;
      });
      expect(concatenatedText.trim()).to.equal('');
  });

  it('should show password confirmation when deleting a single user after it was cancelled first', async function () {
      await page.waitForSelector('.pagedUsersList:not(.loading)');
      await page.waitForTimeout(250);

      await (await page.jQuery('.deleteuser:eq(0)')).click();
      const modal = await page.waitForSelector('.modal.open', { visible: true });
      await page.focus('.modal.open #currentUserPassword');
      await page.waitForTimeout(250);
      expect(await modal.screenshot()).to.matchImage({
          imageName: 'delete_single_confirm',
          comparisonThreshold: 0.025
      });
  });

    it('should delete a single user when the modal is confirmed is clicked', async function () {
        await page.type('.modal.open #currentUserPassword', superUserPassword);
        await (await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();

        await page.mouse.move(-10, -10);
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'delete_single',
            comparisonThreshold: 0.025,
        });
    });

    it('should show password confirmation when deleting multiple user using bulk action', async function () {
        await page.click('th.select-cell input + span'); // select displayed rows

        await page.click('.bulk-actions.btn');
        await (await page.jQuery('#user-list-bulk-actions a:contains(Delete Users)')).click();
        const modal = await page.waitForSelector('.modal.open', { visible: true });
        await page.waitForTimeout(250); // wait for the open animation before focusing
        // Focus the field right before capturing so it shows the focused (green) state; page.focus
        // alone was intermittently lost by capture time under the new headless Chrome.
        await page.evaluate(() => document.querySelector('.modal.open #currentUserPassword').focus());
        await page.waitForTimeout(100);
        expect(await modal.screenshot()).to.matchImage({
          imageName: 'delete_bulk_confirm',
          comparisonThreshold: 0.025
        });
    });

    it('should delete selected users when delete users bulk action is used', async function () {
        await page.type('.modal.open #currentUserPassword', superUserPassword);
        await (await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();

        await page.mouse.move(-10, -10);
        await page.waitForSelector('.pagedUsersList:not(.loading)');

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'delete_bulk_access',
            comparisonThreshold: 0.025,
        });
    });

    it('should show the add new user form when the add new user button is clicked', async function () {
        await page.click('.add-user-container .btn');
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('add_new_user_form');
    });

    it('should show confirmation when inviting a user', async function () {
        await page.type('#user_login', '000newuser');
        await page.type('#user_email', 'theuser@email.com');

        await page.click('.userInviteForm .siteSelector a.title');
        await (await page.jQuery('.userInviteForm .siteSelector .mtm-dropdownPanel__menu a:eq(1):visible', { waitFor: true })).click();

        await page.evaluate(() => $('.userInviteForm .matomo-save-button input').click());
        const modal = await page.waitForSelector('.modal.open', { visible: true });
        await page.focus('.modal.open #currentUserPassword');
        await page.waitForTimeout(250);
        expect(await modal.screenshot()).to.matchImage({
            imageName: 'invite_confirm',
            comparisonThreshold: 0.025
        });
    });

    it('should show the edit user form when user has been invited', async function () {
        await page.type('.modal.open #currentUserPassword', superUserPassword);
        await (await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();
        await page.waitForFunction(() => $('.modal.open').length === 0);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('user_created');
    });

    it('should warn about invitation resend when changing email', async function () {
        await page.evaluate(() => $('.userEditForm #user_email').val('theuser2@email.com'));
        await page.evaluate(() => $('.userEditForm .matomo-save-button input:visible').click());
        await page.waitForTimeout(100);
        await page.waitForFunction(() => $('.modal.open:visible').length)
        const modal = await page.jQuery('.modal.open:visible');
        await page.focus('.modal.open #currentUserPassword');
        await page.waitForTimeout(250);
        expect(await modal.screenshot()).to.matchImage({
          imageName: 'user_invited_change',
          comparisonThreshold: 0.025
        });
    });

    it('should show the permissions edit when the permissions tab is clicked', async function () {
        // close modal from previous step
        await (await page.jQuery('.confirm-password-modal .modal-close.modal-no:visible')).click();
        await page.waitForNetworkIdle();

        // close leftover toasts one at a time (closing one re-mounts the next), so none times out mid-screenshot
        await page.waitForFunction(() => {
            $('#notificationContainer .notification .close').first().click();
            return !$('#notificationContainer .notification').length;
        });

        await page.click('.userEditForm .menuPermissions');
        await page.mouse.move(0, 0);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_edit',
            comparisonThreshold: 0.0005,
        });
    });

    it('should select all sites in search when in table link is clicked', async function () {
        // remove filters
        await page.evaluate(function () {
            $('div.site-filter>input').val('').change();
            $('.access-filter select').val('string:').change();
        });
        await page.waitForNetworkIdle();

        await page.click('.userPermissionsEdit th.select-cell input + span');
        await page.waitForTimeout(500);
        await page.evaluate(() => $('.userPermissionsEdit tr.select-all-row a').click());
        await page.waitForTimeout(500);
        await page.mouse.move(0, 0);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_all_rows_in_search',
            comparisonThreshold: 0.0005,
        });
    });

    it('should add access to all websites when bulk access is used on all websites in search', async function () {
        await page.click('.userPermissionsEdit .bulk-actions > .dropdown-trigger.btn');
        await (await page.jQuery('#user-permissions-edit-bulk-actions>li:first>a')).hover();
        await (await page.jQuery('#user-permissions-edit-bulk-actions a:contains(Write)')).click();

        await page.waitForTimeout(250); // animation
        await page.waitForSelector('.change-access-confirm-modal', { visible: true });

        const yes = await page.jQuery('.userPermissionsEdit .change-access-confirm-modal .modal-close:not(.modal-no):visible');
        await yes.click();

        await page.waitForNetworkIdle();
        await page.waitForTimeout(250); // animation

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_all_sites_access',
            comparisonThreshold: 0.0005,
        });
    });

    it('should go to the next results page when the next button is clicked', async function () {
        await page.click('.sites-for-permission-pagination a.next');
        await page.waitForNetworkIdle();
        await waitForAccessHeaderSettled();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_next',
            // the access-level header height still varies slightly run-to-run after the settle wait;
            // tolerate that shift rather than flake
            comparisonThreshold: 0.03,
        });
    });

    it('should remove access to a single site when noaccess is selected', async function () {
        await page.evaluate(() => $('#sitesForPermission .role-select select').first().val('string:noaccess').change());
        await page.waitForSelector('.change-access-confirm-modal', { visible: true });
        await page.waitForTimeout(250); // animation

        await (await page.jQuery('.userPermissionsEdit .change-access-confirm-modal .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();
        await page.waitForTimeout(250); // animation

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_remove_single',
            comparisonThreshold: 0.0005,
        });
    });

    it('should select multiple rows when individual row selects are clicked', async function () {
        await (await page.jQuery('#sitesForPermission td.select-cell input:eq(0) + span')).click();
        await (await page.jQuery('#sitesForPermission td.select-cell input:eq(3) + span')).click();
        await (await page.jQuery('#sitesForPermission td.select-cell input:eq(8) + span')).click();
        await page.mouse.move(-10, -10);
        await page.waitForTimeout(1000); // for checkbox animations

        expect(await (await page.$('.usersManager')).screenshot()).to.matchImage({
            imageName: 'permissions_select_multiple',
            comparisonThreshold: 0.0005,
        });
    });

    it('should set access to selected sites when set bulk access is used', async function () {
        await page.click('.userPermissionsEdit .bulk-actions > .dropdown-trigger.btn');
        await page.waitForTimeout(500); // animation
        await (await page.jQuery('#user-permissions-edit-bulk-actions>li:first > a')).hover();
        await page.waitForTimeout(500); // animation
        await (await page.jQuery('#user-permissions-edit-bulk-actions a:contains(Admin):visible', { waitFor: true })).click();

        await page.waitForSelector('.confirm-password-modal.open', { visible: true });
        await confirmOpenPasswordModal();
        await page.mouse.move(-10, -10);
        await page.waitForNetworkIdle();
        await page.waitForTimeout(500);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_bulk_access_set',
            comparisonThreshold: 0.025
        });
    });

    it('should filter the permissions when the filters are used', async function () {
        await page.evaluate(function () {
            $('.userPermissionsEdit .access-filter select').val('string:admin').change();
        });
        await page.waitForNetworkIdle();
        await page.type('.userPermissionsEdit div.site-filter>input', 'hunter');
        await page.waitForNetworkIdle();
        await page.waitForSelector('#sitesForPermission tr', { visible: true });
        await page.waitForTimeout(1000);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_filters',
            comparisonThreshold: 0.0005
        });
    });

    it('should select all displayed rows when the select all checkbox is clicked', async function () {
        await page.click('.userPermissionsEdit th.select-cell input + span');
        await page.waitForTimeout(400); // for checkbox animations
        await page.mouse.move(-10, -10);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_select_all',
            comparisonThreshold: 0.0005
        });
    });

    it('should set access to all sites selected when set bulk access is used', async function () {
        await page.click('.userPermissionsEdit .bulk-actions > .dropdown-trigger.btn');
        await page.waitForTimeout(250); // animation
        await (await page.jQuery('#user-permissions-edit-bulk-actions>li:first > a:visible')).hover();
        await page.waitForTimeout(250); // animation
        await (await page.jQuery('#user-permissions-edit-bulk-actions a:contains(View)', { waitFor: true })).click();
        await page.waitForTimeout(250); // animation

        await (await page.jQuery('.change-access-confirm-modal .modal-close:not(.modal-no):visible')).click();

        // The password-confirmation modal only appears when re-authentication is required (e.g. on CI); fill it when shown.
        await page.waitForTimeout(500);
        if (await page.evaluate(() => $('.confirm-password-modal.open:visible').length > 0)) {
            await confirmOpenPasswordModal();
        }
        await page.waitForNetworkIdle();

        await page.evaluate(function () { // remove filter
            $('.access-filter select').val('string:some').change();
        });
        await page.waitForNetworkIdle();
        await page.waitForFunction(() => !$('.userPermissionsEdit').hasClass('loading'));

        const roles = await getVisibleSiteRoles();

        expect(roles.hunter12).to.equal('string:view');
        expect(roles.hunter32).to.equal('string:view');
        expect(roles.hunter82).to.equal('string:view');
        expect(roles.hunter2).to.equal('string:write');
        expect(roles.hunter22).to.equal('string:write');
    });

    it('should set access to single site when select in table is used', async function () {
        await page.evaluate(function () {
            $('.userPermissionsEdit .role-select:eq(0) select').val('string:admin').change();
        });

        await page.waitForSelector('.confirm-password-modal.open', { visible: true });
        await page.waitForTimeout(100); // animation
        await confirmOpenPasswordModal();
        await page.mouse.move(-10, -10); // avoid hovering the changed row after the modal closes
        await page.waitForNetworkIdle();
        await waitForAccessHeaderSettled();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_single_site_access',
            // the access-level header height still varies slightly run-to-run after the settle wait;
            // tolerate that shift rather than flake
            comparisonThreshold: 0.03
        });
    });

    it('should set a capability to single site when capability checkbox is clicked', async function () {
        await page.evaluate(() => $('.addCapability:eq(0) .select-wrapper').click());
        await page.waitForFunction('$(".expandableList:visible").length > 0');
        await page.evaluate(() => $('.expandableList:visible .expandableListCategory:contains(Tag Manager)').click());
        await page.waitForFunction('$(".expandableList:visible .secondLevel:visible").length > 0');
        await page.evaluate(() => $('.expandableList:visible .expandableListItem:contains(Publish Live Container)').click());

        await page.waitForTimeout(250); // animation

        await (await page.jQuery('.userPermissionsEdit .confirmCapabilityToggle .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();

        await page.waitForTimeout(250); // animation

        expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'permissions_capability_single_site',
            comparisonThreshold: 0.0005
        });
    });

    it('should remove access to displayed rows when remove bulk access is clicked', async function () {
        // remove filters
        await page.evaluate(function () {
            $('.userPermissionsEdit div.site-filter>input').val('').change();
            $('.userPermissionsEdit .access-filter select').val('string:some').change();
        });

        await page.waitForNetworkIdle();
        await page.click('input#perm_edit_select_all + span');

        await page.waitForSelector('.userPermissionsEdit tr.select-all-row a');
        await page.click('.userPermissionsEdit tr.select-all-row a');

        await page.waitForTimeout(250);

        await page.click('.userPermissionsEdit .bulk-actions > .dropdown-trigger.btn');
        await (await page.jQuery('.userPermissionsEdit a:contains(Remove Permissions)')).click();

        await (await page.jQuery('.delete-access-confirm-modal .modal-close:not(.modal-no):visible')).click();
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('permissions_remove_access');
    });

    it('should require password confirmation when giving admin access to all websites', async function () {
        await page.evaluate(function () {
            $('#all-sites-access-select select').val('string:admin').change();
        });
        await page.waitForTimeout(250);
        await (await page.jQuery('#all-sites-access-select + a.btn')).click();

        // granting admin must open the password confirmation modal, not the plain confirm modal
        await page.waitForSelector('.confirm-password-modal.open', { visible: true });
        const plainConfirmVisible = await page.evaluate(
            () => $('.confirm-give-access-all-sites.open').length > 0,
        );
        expect(plainConfirmVisible).to.equal(false);

        // abort to leave the user's permissions unchanged for the following tests
        await (await page.jQuery('.confirm-password-modal.open .modal-close.modal-no:visible')).click();
        await page.waitForSelector('.confirm-password-modal.open', { hidden: true });
        await page.evaluate(function () {
            $('#all-sites-access-select select').val('string:view').change();
        });
        await page.mouse.move(-10, -10);
        await page.waitForTimeout(300);
    });

    it('should display the superuser access tab when the superuser tab is clicked', async function () {
        await page.click('.userEditForm .menuSuperuser');
        await page.mouse.move(0, 0);
        await page.waitForTimeout(100);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('superuser_tab');
    });

    it('should show superuser confirm modal when the superuser toggle is clicked', async function () {
        await page.click('.userEditForm #superuser_access+span');
        const elem = await page.$('.modal.open');
        await page.waitForTimeout(500);

        expect(await elem.screenshot()).to.matchImage('superuser_confirm');
    });

    it('should fail to set superuser access if password is wrong', async function () {
        await page.type('.modal.open #currentUserPassword', 'wrongpassword');
        await page.evaluate(() => $('.modal.open .modal-close:not(.modal-no):visible').click());
        await page.waitForNetworkIdle();

        await page.waitForSelector('.notification-error', { visible: true });

        const notificationHtml = await page.evaluate(() => $('.notification-error>div>div').html());
        expect(notificationHtml).to.equal('The current password you entered is not correct.');
    });

    it('should give the user superuser access when the superuser modal is confirmed', async function () {
        await page.click('.userEditForm #superuser_access+span');
        await page.waitForSelector('.confirm-password-modal.open #currentUserPassword', { visible: true });

        await confirmOpenPasswordModal();
        await page.waitForNetworkIdle();
        await page.waitForTimeout(500);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('superuser_set');
    });

    it('should go back to the manage users page when the back link is clicked', async function () {
        await page.click('.userEditForm .entityCancelLink');
        await page.waitForSelector('.pagedUsersList');

        await page.evaluate(function () { // remove filter so new user shows
            $('#user-text-filter').val('').change();
        });
        await page.waitForNetworkIdle();
        await page.waitForSelector('.pagedUsersList:not(.loading)');
        await page.waitForTimeout(1000); // rendering
        await page.mouse.move(-10, -10);

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('manage_users_back');
    });

    // The quick links widget and the no-data screen link here with showadduser=1. That used to
    // open the edit form with no user, which fetched permissions for an empty login and showed
    // an error banner.
    it('should open the invite form when showadduser is in the URL', async function () {
        let sitesAccessRequests = 0;
        const requestHandler = (request) => {
            if (request.url().indexOf('UsersManager.getSitesAccessForUser') !== -1) {
                sitesAccessRequests += 1;
            }
        };

        page.webpage.on('request', requestHandler);
        try {
            await page.goto(url + '&showadduser=1');
            await page.waitForNetworkIdle();
            await page.waitForSelector('.userInviteForm', { visible: true });

            expect(sitesAccessRequests).to.equal(0);
            expect(await page.evaluate(() => $('.notification-error:visible').length)).to.equal(0);
        } finally {
            page.webpage.off('request', requestHandler);
            // the next test reloads the current url, so put the users list back
            await page.goto(url);
        }
    });

  // Superuser test for editing their own user
  describe('UsersManager_000newuser_view', function () {
    before(async function () {
      testEnvironment.fakeIdentity = '000newuser';
      await testEnvironment.save();
    });

    after(async () => {
      delete testEnvironment.fakeIdentity;
      testEnvironment.save();
    });

    it('should disable the superuser access checkbox when editing own user', async function () {
      testEnvironment.fakeIdentity = '000newuser';
      await testEnvironment.save();

      await page.reload();
      await page.waitForNetworkIdle();
      await (await page.jQuery('.usersManager table td:contains("000newuser") ~ td.actions-cell .icon-edit', { waitFor: true })).click();
      await page.waitForSelector('.userEditForm .menuSuperuser');
      await page.click('.userEditForm .menuSuperuser a');

      await (await page.jQuery('#superuser_access')).hover();
      await page.waitForSelector('.ui-tooltip');

      // Use DOM comparison to check tooltip text since image comparison is overkill
      const toolTipHtml = await page.evaluate(() => $('.ui-tooltip').html());
      expect(toolTipHtml).to.equal('<div class="ui-tooltip-content">You cannot revoke your own superuser access.</div>');

      // Move mouse away from input for the screenshot
      await page.mouse.move(0, 0);
      await page.waitForTimeout(100);

      expect(await page.screenshotSelector('.usersManager')).to.matchImage('superuser_tab_current_user');
    });
  });

    it('should display the superuser access tab when the superuser tab is clicked with ActivityLog', async function () {
      testEnvironment.pluginsToLoad = ['ActivityLog'];
      await testEnvironment.save();

      await page.reload();
      await page.waitForTimeout(100);

      await (await page.jQuery('button.edituser:eq(0)', { waitFor: true })).click();
      await page.waitForTimeout(250);
      await page.waitForNetworkIdle();

      await page.click('.userEditForm .menuSuperuser');
      await page.mouse.move(0, 0);
      await page.waitForTimeout(100);

      expect(await page.screenshotSelector('.usersManager')).to.matchImage('superuser_tab_activityLog');
    });

    it('should display the superuser access tab when the superuser tab is clicked without Marketplace', async function () {
      testEnvironment.pluginsToUnload = ['ActivityLog', 'Marketplace'];
      await testEnvironment.save();

      await page.reload();
      await page.waitForTimeout(100);

      await (await page.jQuery('button.edituser:eq(0)', { waitFor: true })).click();
      await page.waitForTimeout(250);
      await page.waitForNetworkIdle();

      await page.click('.userEditForm .menuSuperuser');
      await page.mouse.move(0, 0);
      await page.waitForTimeout(100);

      testEnvironment.pluginsToLoad = ['Marketplace'];
      await testEnvironment.save();

      expect(await page.screenshotSelector('.usersManager')).to.matchImage('superuser_tab_no_marketplace');
    });

    it('should show the edit user form when the edit icon in a row is clicked', async function () {
        await page.reload();
        await page.waitForTimeout(100);

        await (await page.jQuery('button.edituser:eq(2)', { waitFor: true })).click();
        await page.waitForTimeout(250);
        await page.waitForNetworkIdle();

        expect(await page.screenshotSelector('.usersManager')).to.matchImage('edit_user_form');
    });

    it('should ask for password confirmation when trying to change email', async function () {
        await page.evaluate(function () {
            $('.userEditForm #user_email').val('testlogin3@example.com').change();
        });
        await page.waitForTimeout(100);

        var btnSave = await page.jQuery('.userEditForm .basic-info-tab .matomo-save-button .btn', { waitFor: true });
        await btnSave.click();

        await page.waitForTimeout(500); // animation

        await page.click('.modal.open h2'); // remove focus from input for screenshot

        const elem = await page.$('.modal.open');
        expect(await elem.screenshot()).to.matchImage('edit_user_basic_asks_confirmation');
    });

    it('should show error when wrong password entered', async function () {
        await page.type('.modal.open #currentUserPassword', 'test123456');

        var btnNo = await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible');
        await btnNo.click();

        await page.waitForTimeout(500); // animation
        await page.waitForNetworkIdle();
        await page.waitForSelector('#notificationContainer .notification');


        expect(await page.screenshotSelector('.admin#content,#notificationContainer')).to.matchImage('edit_user_basic_confirmed_wrong_password');
    });

    it('should show resend confirm when resend clicked', async function () {
        await page.goto(url);
        await (await page.jQuery('.resend')).click();
        await page.waitForTimeout(500); // animation
        const elem = await page.waitForSelector('.resend-invite-confirm-modal', { visible: true });
        expect(await elem.screenshot()).to.matchImage('resend_popup');
    });

    it('should show invite link copied when copy clicked', async function () {
        await (await page.jQuery('.resend-invite-confirm-modal .btn-copy-link')).click();

        await page.waitForTimeout(500); // animation
        // password confirm
        await page.type('.confirm-password-modal #currentUserPassword', superUserPassword);
        await (await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible')).click();

        await page.waitForTimeout(500); // animation
        await page.waitForNetworkIdle();

      expect(await page.screenshotSelector('.usersManager')).to.matchImage('copied_success');
    });

    it('should show resend success message', async function() {
        await (await page.jQuery('.resend-invite-confirm-modal .btn-resend')).click();

        await page.waitForTimeout(500); // animation
        // password confirm
        await page.type('.confirm-password-modal #currentUserPassword', superUserPassword);
        await (await page.jQuery('.confirm-password-modal .modal-close:not(.modal-no):visible')).click();

        await page.waitForSelector('#notificationContainer .notification');
        await page.waitForNetworkIdle();
        expect(await page.screenshotSelector('#notificationContainer .notification')).to.matchImage('resend_success');
    });


    // admin user tests
    describe('UsersManager_admin_view', function () {
        before(async function () {
            var idSites = [];
            for (var i = 1; i !== 46; ++i) {
                idSites.push(i);
            }

            testEnvironment.idSitesAdminAccess = idSites;
            testEnvironment.save();

            await page.webpage.setViewport({
                width: 1250,
                height: 768
            });
        });

        after(function () {
            delete testEnvironment.idSitesAdminAccess;
            testEnvironment.save();
        });

        it('should hide columns & functionality if an admin user views the manage user page', async function () {
            await page.goto(url);

            expect(await page.screenshotSelector('.usersManager')).to.matchImage({
            imageName: 'admin_load',
            comparisonThreshold: 0.025,
        });
        });

        it('should show the add user form for admin users', async function () {
            await page.click('.add-user-container .btn');
            await page.waitForNetworkIdle();

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_add_user');
        });

        it('should not allow editing basic info for admin users', async function () {
            await page.click('.userInviteForm .entityCancelLink');
            await (await page.jQuery('button.edituser:eq(1)')).click();
            await page.waitForNetworkIdle();

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('edit_user_basic_info');
        });

        it('should allow editing user permissions for admin users', async function () {
            await page.click('.userEditForm .menuPermissions');
            await page.mouse.move(-10, -10);

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_edit_permissions');
        });

      it('should filter editing user permissions by access', async function () {
            await page.evaluate(function () {
              $('.access-filter select').val('string:admin').change();
            });
            await page.waitForTimeout(500); // wait for animation

            await page.mouse.move(-10, -10);

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_filter_permissions');
      });

        it('should show the add existing user modal', async function () {
            await page.click('.userEditForm .entityCancelLink');

            await page.click('.add-existing-user');
            await page.waitForTimeout(500); // wait for animation

            const elem = await page.$('.add-existing-user-modal');
            expect(await elem.screenshot()).to.matchImage('admin_existing_user_modal');
        });

        it('should add a user by email when an email is entered', async function () {
            await page.type('input[name="add-existing-user-email"]', '0login3conchords@example.com');
            await page.waitForSelector('.add-existing-user-modal');
            await (await page.jQuery('.add-existing-user-modal .modal-close:not(.modal-no):visible')).click();
            await page.waitForNetworkIdle();

            await page.evaluate(function () { // show new user
                $('#user-text-filter').val('0login3conchords@example.com').change();
            });

            await page.mouse.move(-10, -10);

            await page.waitForNetworkIdle();
            await page.waitForSelector('.pagedUsersList:not(.loading)');
            await page.waitForTimeout(1000); // for opacity to change

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_add_user_by_email');
        });

        it('should add a user by username when a username is entered', async function () {
            await page.click('.add-existing-user');
            await page.waitForSelector('.add-existing-user-modal');
            await page.evaluate(() => $('input[name="add-existing-user-email"]').val('').change());
            await page.type('input[name="add-existing-user-email"]', '10login8');
            await (await page.jQuery('.add-existing-user-modal .modal-close:not(.modal-no):visible')).click();
            await page.waitForNetworkIdle();

            await page.evaluate(function () { // show new user
                $('#user-text-filter').val('10login8').change();
            });

            await page.mouse.move(-10, -10);

            await page.waitForNetworkIdle();
            await page.waitForSelector('.pagedUsersList:not(.loading)');
            await page.waitForTimeout(1000); // for opacity to change

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_add_user_by_login');
        });

        it('should fail if an email/username that does not exist is entered', async function () {
            await page.click('.add-existing-user');
            await page.evaluate(() => $('input[name="add-existing-user-email"]').val('').change());
            await page.type('input[name="add-existing-user-email"]', 'sldkjfsdlkfjsdkl');
            await page.waitForSelector('.add-existing-user-modal');
            await (await page.jQuery('.add-existing-user-modal .modal-close:not(.modal-no):visible')).click();
            await page.waitForNetworkIdle();

            await page.evaluate(function () { // show no user added
                $('#user-text-filter').val('sldkjfsdlkfjsdkl').change();
            });

            await page.mouse.move(-10, -10);

            await page.waitForNetworkIdle();
            await page.waitForSelector('.pagedUsersList:not(.loading)');
            await page.waitForTimeout(1000); // for opacity to change

            expect(await page.screenshotSelector('.usersManager')).to.matchImage('admin_add_user_not_exists');
        });
    });
});
