/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { defineComponent } from 'vue';

vi.mock('CoreHome', () => ({
  ActivityIndicator: { template: '<div />' },
  AjaxHelper: { fetch: vi.fn(), post: vi.fn() },
  ContentBlock: { template: '<div><slot /></div>' },
  translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
}));

vi.mock('CorePluginsAdmin', () => ({
  PasswordConfirmation: defineComponent({
    name: 'PasswordConfirmationStub',
    props: { requireDeleteConfirmation: { type: Boolean, default: false } },
    template: '<div><slot /></div>',
  }),
  SaveButton: { template: '<div />' },
}));

import { mount, flushPromises } from '@vue/test-utils';
import { AjaxHelper } from 'CoreHome';
import GranularComplianceOverview from './GranularComplianceOverview.vue';

const RAW_DATA_RETENTION = 'PrivacyManager.ReportRetention';

function setting(id: string, enforced: boolean) {
  return {
    id,
    name: id,
    whatItDoes: '',
    impact: '',
    status: 'notApplied',
    enforced,
    toggleable: true,
    section: 'settings',
  };
}

async function mountOverviewFor(
  idSite: string,
  rawDataRetentionDays: number|null,
  ...settings: ReturnType<typeof setting>[]
) {
  (AjaxHelper.fetch as ReturnType<typeof vi.fn>).mockResolvedValue({
    policy: 'cnil_v1',
    title: 'CNIL',
    description: '',
    configControlled: false,
    policyEnforced: false,
    settings,
  });

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(GranularComplianceOverview as any, {
    props: {
      idSite,
      complianceType: 'cnil_v1',
      title: 'CNIL',
      rawDataRetentionDays,
    },
    global: {
      // the table renders one row per setting and is covered by its own spec
      stubs: { GranularComplianceTable: true },
      mocks: {
        translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
        $sanitize: (html: string) => html,
      },
    },
  });

  await flushPromises();

  return wrapper;
}

function mountOverview(...settings: ReturnType<typeof setting>[]) {
  return mountOverviewFor('1', 180, ...settings);
}

function confirmationText(wrapper: Awaited<ReturnType<typeof mountOverviewFor>>) {
  return wrapper.findComponent({ name: 'PasswordConfirmationStub' }).find('p').text();
}

function requiresTypedDeletion(wrapper: Awaited<ReturnType<typeof mountOverview>>) {
  return wrapper.findComponent({ name: 'PasswordConfirmationStub' })
    .props('requireDeleteConfirmation');
}

describe('PrivacyManager/GranularComplianceOverview', () => {
  it('asks for a password alone while raw data retention stays as it is', async () => {
    const wrapper = await mountOverview(setting(RAW_DATA_RETENTION, false));

    expect(requiresTypedDeletion(wrapper)).toBe(false);
  });

  // the save posts the changed settings only, so leaving retention as it was schedules no
  // deletion and the word would be asked for nothing
  it('asks for a password alone while raw data retention stays enforced', async () => {
    const wrapper = await mountOverview(setting(RAW_DATA_RETENTION, true));

    expect(requiresTypedDeletion(wrapper)).toBe(false);
  });

  it('asks for the deletion to be typed out once raw data retention is switched on', async () => {
    const wrapper = await mountOverview(setting(RAW_DATA_RETENTION, false));

    wrapper.vm.toggleSetting(RAW_DATA_RETENTION);
    await wrapper.vm.$nextTick();

    expect(requiresTypedDeletion(wrapper)).toBe(true);
  });

  // the deletion of old raw data is instance wide, so only an all websites save turns it on
  it('names the days raw data is deleted after when retention is switched on for all websites', async () => {
    const wrapper = await mountOverviewFor('all', 180, setting(RAW_DATA_RETENTION, false));

    wrapper.vm.toggleSetting(RAW_DATA_RETENTION);
    await wrapper.vm.$nextTick();

    expect(requiresTypedDeletion(wrapper)).toBe(true);
    expect(confirmationText(wrapper))
      .toBe('PrivacyManager_ComplianceEnforceRetentionAndDeletionConfirmBody|180');
  });

  it('does not say the deletion is turned on when retention is switched on for one website', async () => {
    const wrapper = await mountOverview(setting(RAW_DATA_RETENTION, false));

    wrapper.vm.toggleSetting(RAW_DATA_RETENTION);
    await wrapper.vm.$nextTick();

    expect(confirmationText(wrapper)).toBe('PrivacyManager_ComplianceEnforceRetentionConfirmBody');
  });

  // e.g. while the deletion settings may only be changed in the config file
  it('does not say the deletion is turned on when the save leaves it alone', async () => {
    const wrapper = await mountOverviewFor('all', null, setting(RAW_DATA_RETENTION, false));

    wrapper.vm.toggleSetting(RAW_DATA_RETENTION);
    await wrapper.vm.$nextTick();

    expect(confirmationText(wrapper)).toBe('PrivacyManager_ComplianceEnforceRetentionConfirmBody');
  });

  it('asks for a password alone when another setting is switched on', async () => {
    const wrapper = await mountOverview(
      setting(RAW_DATA_RETENTION, false),
      setting('DevicesDetection.DeviceModelDetectionDisabled', false),
    );

    wrapper.vm.toggleSetting('DevicesDetection.DeviceModelDetectionDisabled');
    await wrapper.vm.$nextTick();

    expect(requiresTypedDeletion(wrapper)).toBe(false);
  });

  it('asks for a password alone when another setting changes with retention on', async () => {
    const wrapper = await mountOverview(
      setting(RAW_DATA_RETENTION, true),
      setting('DevicesDetection.DeviceModelDetectionDisabled', false),
    );

    wrapper.vm.toggleSetting('DevicesDetection.DeviceModelDetectionDisabled');
    await wrapper.vm.$nextTick();

    expect(requiresTypedDeletion(wrapper)).toBe(false);
  });

  it('fetches the settings again in place when the page asks for a reload', async () => {
    const wrapper = await mountOverview(setting('A.One', false));
    const fetchMock = AjaxHelper.fetch as ReturnType<typeof vi.fn>;
    const fetchCount = fetchMock.mock.calls.length;

    await wrapper.setProps({ reloadCount: 1 });
    await flushPromises();

    expect(fetchMock.mock.calls.length).toBe(fetchCount + 1);
    expect(fetchMock).toHaveBeenLastCalledWith(
      expect.objectContaining({ idSite: '1', method: 'PrivacyManager.getCompliancePolicySettings' }),
      expect.anything(),
    );
  });
});
