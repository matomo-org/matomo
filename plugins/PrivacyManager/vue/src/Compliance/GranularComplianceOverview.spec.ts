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

async function mountOverviewWith(
  idSite: string,
  wholePolicyActive: 'all' | 'site' | null,
  ...settings: ReturnType<typeof setting>[]
) {
  (AjaxHelper.fetch as ReturnType<typeof vi.fn>).mockResolvedValue({
    policy: 'cnil_v1',
    title: 'CNIL',
    description: '',
    configControlled: false,
    policyEnforced: false,
    wholePolicyActive,
    settings,
  });

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(GranularComplianceOverview as any, {
    props: { idSite, complianceType: 'cnil_v1', title: 'CNIL' },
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

async function mountOverview(...settings: ReturnType<typeof setting>[]) {
  return mountOverviewWith('1', null, ...settings);
}

function requiresTypedDeletion(wrapper: Awaited<ReturnType<typeof mountOverviewWith>>) {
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
  it('shows no whole-policy notice while the policy is not on as a whole', async () => {
    const wrapper = await mountOverview(setting(RAW_DATA_RETENTION, false));

    expect(wrapper.find('.granularComplianceWholePolicy').exists()).toBe(false);
  });

  it('offers to turn off a policy on as a whole for this website', async () => {
    const wrapper = await mountOverviewWith('1', 'site', setting(RAW_DATA_RETENTION, true));

    expect(wrapper.find('.granularComplianceWholePolicy').text())
      .toContain('PrivacyManager_ComplianceWholePolicyActiveWebsite|CNIL');
    expect(wrapper.find('.granularComplianceWholePolicyTurnOff').exists()).toBe(true);
  });

  it('offers to turn off a policy on for all websites while configuring all websites', async () => {
    const wrapper = await mountOverviewWith('all', 'all', setting(RAW_DATA_RETENTION, true));

    expect(wrapper.find('.granularComplianceWholePolicy').text())
      .toContain('PrivacyManager_ComplianceWholePolicyActiveAllWebsites|CNIL');
    expect(wrapper.find('.granularComplianceWholePolicyTurnOff').exists()).toBe(true);
  });

  it('points a website to All Websites to turn off a policy on for all websites', async () => {
    const wrapper = await mountOverviewWith('1', 'all', setting(RAW_DATA_RETENTION, true));

    expect(wrapper.find('.granularComplianceWholePolicy').text())
      .toContain('PrivacyManager_ComplianceWholePolicyActiveAllWebsitesFromWebsite|CNIL');
    expect(wrapper.find('.granularComplianceWholePolicyTurnOff').exists()).toBe(false);
  });

  it('turns the whole policy off once the password is confirmed', async () => {
    // jsdom has no scrollIntoView, which bringing the outcome into view calls
    Element.prototype.scrollIntoView = vi.fn();
    const postMock = AjaxHelper.post as ReturnType<typeof vi.fn>;
    postMock.mockReset();
    postMock.mockResolvedValue(true);
    const wrapper = await mountOverviewWith('1', 'site', setting(RAW_DATA_RETENTION, true));
    const dialog = wrapper.findAllComponents({ name: 'PasswordConfirmationStub' })
      .find((stub) => stub.text().includes('PrivacyManager_ComplianceWholePolicyTurnOffConfirm'));

    // outside the notice, whose link styles would apply to the dialog's buttons
    expect(wrapper.find('.granularComplianceWholePolicy').text())
      .not.toContain('PrivacyManager_ComplianceWholePolicyTurnOffConfirm');
    expect(dialog!.attributes('model-value')).toBe('false');

    await wrapper.find('.granularComplianceWholePolicyTurnOff').trigger('click');
    expect(dialog!.attributes('model-value')).toBe('true');

    dialog!.vm.$emit('confirmed', 'pw');
    await flushPromises();

    expect(postMock).toHaveBeenCalledWith(
      expect.objectContaining({ method: 'PrivacyManager.setComplianceStatus', idSite: '1', enforce: 0 }),
      { passwordConfirmation: 'pw' },
      expect.anything(),
    );
    expect(dialog!.attributes('model-value')).toBe('false');
  });
});
