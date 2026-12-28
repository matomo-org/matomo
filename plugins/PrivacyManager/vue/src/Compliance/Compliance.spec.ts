/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

vi.mock('CoreHome', () => ({
  ActivityIndicator: { template: '<div />' },
  AjaxHelper: { fetch: vi.fn(), post: vi.fn() },
  ContentBlock: { template: '<div />' },
  EnrichedHeadline: { template: '<div><slot /></div>' },
  Matomo: { siteName: 'Site 2', helper: { htmlDecode: (value: string) => value } },
  MatomoModal: {
    name: 'MatomoModal',
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: '<div v-if="modelValue" class="matomoModalStub"><slot /><slot name="footer" /></div>',
  },
  MatomoUrl: { urlParsed: { value: {} } },
  SiteSelector: {
    props: ['modelValue', 'placeholder', 'showAllSitesItem'],
    emits: ['update:modelValue'],
    template: '<div />',
  },
  translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
}));

vi.mock('CorePluginsAdmin', () => ({
  PasswordConfirmation: { template: '<div />' },
  SaveButton: { template: '<div />' },
  Field: {
    props: ['modelValue', 'options', 'title', 'name', 'uicontrol'],
    emits: ['update:modelValue'],
    template: '<div />',
  },
}));

vi.mock('./Compliance.store', () => ({
  fetchCompliancePolicies: vi.fn().mockResolvedValue([
    { id: 'cnil_v1', title: 'CNIL', description: 'CNIL description' },
  ]),
}));

import { defineComponent } from 'vue';
import { mount, flushPromises } from '@vue/test-utils';
import { MatomoUrl, SiteSelector } from 'CoreHome';
import { Field } from 'CorePluginsAdmin';
import Compliance from './Compliance.vue';
import ComplianceOverview from './ComplianceOverview.vue';
import GranularComplianceOverview from './GranularComplianceOverview.vue';
import HybridTracking from './HybridTracking.vue';

const openSaveConfirmation = vi.fn();

async function createWrapper(urlParams = {}, props = {}) {
  (MatomoUrl.urlParsed as { value: Record<string, unknown> }).value = urlParams;

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(Compliance as any, {
    props,
    shallow: true,
    global: {
      stubs: {
        MatomoModal: false,
        GranularComplianceOverview: defineComponent({
          name: 'GranularComplianceOverview',
          props: ['idSite', 'complianceType', 'title', 'reloadCount'],
          emits: ['unsavedChanges', 'loadStateChange'],
          methods: { openSaveConfirmation },
          template: '<div />',
        }),
      },
      mocks: {
        translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
        $sanitize: (html: string) => html,
      },
    },
  });
  await flushPromises();

  return wrapper;
}

function scopeField(wrapper: ReturnType<typeof mount>) {
  return wrapper.findComponent(Field);
}

describe('PrivacyManager/Compliance', () => {
  it('configures every website when no scope is requested', async () => {
    const wrapper = await createWrapper({ idSite: '1' });

    expect(scopeField(wrapper).props('modelValue')).toEqual('all');
    expect(wrapper.findComponent(SiteSelector).exists()).toBe(false);
    expect(wrapper.findComponent(ComplianceOverview).props('idSite')).toEqual('all');
    expect(wrapper.find('.complianceScopeNotice').text())
      .toEqual('PrivacyManager_ComplianceScopeAllWebsitesNotice');
  });

  it('offers both scopes and always explains the override behaviour', async () => {
    const wrapper = await createWrapper({ idSite: 'all' });

    expect(scopeField(wrapper).props('options')).toEqual([
      { key: 'all', value: 'General_MultiSitesSummary' },
      { key: 'site', value: 'PrivacyManager_ComplianceScopeSingleWebsite' },
    ]);
    expect(wrapper.find('.complianceScopeOverrideNote').text())
      .toEqual('PrivacyManager_ComplianceScopeOverrideNote');
  });

  it('configures the requested single website', async () => {
    const wrapper = await createWrapper({ idSite: '2', complianceScope: 'site' });

    expect(scopeField(wrapper).props('modelValue')).toEqual('site');
    expect(wrapper.findComponent(SiteSelector).exists()).toBe(true);
    expect(wrapper.findComponent(ComplianceOverview).props('idSite')).toEqual('2');
    expect(wrapper.find('.complianceScopeNotice').text())
      .toEqual('PrivacyManager_ComplianceScopeSingleWebsiteNotice|Site 2');
  });

  it.each([
    { idSite: 'all', complianceScope: 'site' },
    { complianceScope: 'site' },
    {},
  ])('configures every website unless one is named (%o)', async (urlParams) => {
    const wrapper = await createWrapper(urlParams);

    expect(scopeField(wrapper).props('modelValue')).toEqual('all');
    expect(wrapper.findComponent(SiteSelector).exists()).toBe(false);
    expect(wrapper.findComponent(ComplianceOverview).props('idSite')).toEqual('all');
  });

  it('waits for a website to be picked before configuring a single website', async () => {
    const wrapper = await createWrapper({ idSite: '1' });

    await scopeField(wrapper).vm.$emit('update:modelValue', 'site');
    await flushPromises();

    expect(wrapper.findComponent(SiteSelector).exists()).toBe(true);
    expect(wrapper.findComponent(ComplianceOverview).exists()).toBe(false);
    expect(wrapper.find('.complianceScopeNotice').exists()).toBe(false);

    await wrapper.findComponent(SiteSelector).vm.$emit('update:modelValue', { id: 3, name: 'Site 3' });
    await flushPromises();

    expect(wrapper.findComponent(ComplianceOverview).props('idSite')).toEqual('3');
    expect(wrapper.find('.complianceScopeNotice').text())
      .toEqual('PrivacyManager_ComplianceScopeSingleWebsiteNotice|Site 3');
  });

  it('never offers All Websites inside the website selector', async () => {
    const wrapper = await createWrapper({ idSite: '2', complianceScope: 'site' });

    expect(wrapper.findComponent(SiteSelector).props('showAllSitesItem')).toBe(false);
  });

  it('shows the granular overview when the granular dashboard is enabled', async () => {
    const wrapper = await createWrapper({ idSite: 'all' }, { granularComplianceEnabled: true });

    expect(wrapper.findComponent(ComplianceOverview).exists()).toBe(false);
    expect(wrapper.findComponent(GranularComplianceOverview).props('idSite')).toEqual('all');
  });

  it('shows hybrid tracking for the chosen scope only when its feature is enabled', async () => {
    const both = await createWrapper(
      { idSite: '2', complianceScope: 'site' },
      { granularComplianceEnabled: true, hybridTrackingEnabled: true },
    );
    expect(both.findComponent(HybridTracking).props('idSite')).toEqual('2');

    const none = await createWrapper({ idSite: 'all' });
    expect(none.findComponent(HybridTracking).exists()).toBe(false);
  });

  it('shows hybrid tracking above the simple overview without the granular dashboard', async () => {
    const wrapper = await createWrapper({ idSite: 'all' }, { hybridTrackingEnabled: true });

    expect(wrapper.findComponent(HybridTracking).props('idSite')).toEqual('all');
    expect(wrapper.findComponent(ComplianceOverview).exists()).toBe(true);
    expect(wrapper.findComponent(GranularComplianceOverview).exists()).toBe(false);
  });

  it('shows the granular dashboard without hybrid tracking when only that feature is enabled', async () => {
    const wrapper = await createWrapper({ idSite: 'all' }, { granularComplianceEnabled: true });

    expect(wrapper.findComponent(GranularComplianceOverview).exists()).toBe(true);
    expect(wrapper.findComponent(HybridTracking).exists()).toBe(false);
  });

  it('waits for a website to be picked before showing hybrid tracking', async () => {
    const wrapper = await createWrapper(
      { idSite: '1' },
      { granularComplianceEnabled: true, hybridTrackingEnabled: true },
    );

    await scopeField(wrapper).vm.$emit('update:modelValue', 'site');
    await flushPromises();

    expect(wrapper.findComponent(HybridTracking).exists()).toBe(false);
  });

  it('reloads the simple policy tables once hybrid tracking is saved', async () => {
    const wrapper = await createWrapper({ idSite: 'all' }, { hybridTrackingEnabled: true });
    const before = wrapper.findComponent(ComplianceOverview);
    expect(before.props('reloadCount')).toBe(0);

    await wrapper.findComponent(HybridTracking).vm.$emit('saved');
    await flushPromises();

    const after = wrapper.findComponent(ComplianceOverview);
    expect(after.vm).toBe(before.vm);
    expect(after.props('reloadCount')).toBe(1);
  });

  it('reloads the policy tables once hybrid tracking is saved', async () => {
    const wrapper = await createWrapper(
      { idSite: 'all' },
      { granularComplianceEnabled: true, hybridTrackingEnabled: true },
    );
    const before = wrapper.findComponent(GranularComplianceOverview);
    expect(before.props('reloadCount')).toBe(0);

    await wrapper.findComponent(HybridTracking).vm.$emit('saved');
    await flushPromises();

    // reloaded in place, so toggles not saved yet in the tables are kept
    const after = wrapper.findComponent(GranularComplianceOverview);
    expect(after.vm).toBe(before.vm);
    expect(after.props('reloadCount')).toBe(1);
  });

  describe('with policy toggles not saved yet', () => {
    async function createWrapperWithUnsavedChanges(urlParams = {}) {
      const wrapper = await createWrapper(urlParams, { granularComplianceEnabled: true });
      await wrapper.findComponent({ name: 'GranularComplianceOverview' })
        .vm.$emit('unsavedChanges', true);

      return wrapper;
    }

    function overviewIdSite(wrapper: ReturnType<typeof mount>) {
      return wrapper.findComponent({ name: 'GranularComplianceOverview' }).props('idSite');
    }

    beforeEach(() => {
      openSaveConfirmation.mockReset();
    });

    it('asks what to do with them before switching to another website', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await wrapper.findComponent(SiteSelector).vm.$emit('update:modelValue', { id: 3, name: 'Site 3' });
      await flushPromises();

      // the toggles stay with the website they were made for until the prompt is answered
      expect(overviewIdSite(wrapper)).toEqual('2');
      expect(wrapper.find('.matomoModalStub').text())
        .toContain('PrivacyManager_ComplianceUnsavedChangesDescription|Site 2');
    });

    it('asks what to do with them before switching to a single website', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: 'all' });

      await scopeField(wrapper).vm.$emit('update:modelValue', 'site');
      await flushPromises();

      expect(overviewIdSite(wrapper)).toEqual('all');
      expect(wrapper.find('.matomoModalStub').text())
        .toContain('PrivacyManager_ComplianceUnsavedChangesDescription|General_MultiSitesSummary');
    });

    it('keeps the website and its toggles when the switch is cancelled', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();
      await wrapper.find('.complianceUnsavedChangesCancel').trigger('click');
      await flushPromises();

      expect(wrapper.find('.matomoModalStub').exists()).toBe(false);
      expect(scopeField(wrapper).props('modelValue')).toEqual('site');
      expect(wrapper.findComponent(SiteSelector).props('modelValue')).toEqual({ id: '2', name: 'Site 2' });
      expect(overviewIdSite(wrapper)).toEqual('2');
    });

    it('keeps the website when the prompt is closed without an answer', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();
      await wrapper.findComponent({ name: 'MatomoModal' }).vm.$emit('update:modelValue', false);
      await flushPromises();

      expect(scopeField(wrapper).props('modelValue')).toEqual('site');
      expect(overviewIdSite(wrapper)).toEqual('2');
    });

    it('switches once they are discarded', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();
      await wrapper.find('.complianceUnsavedChangesDiscard').trigger('click');
      await flushPromises();

      expect(wrapper.find('.matomoModalStub').exists()).toBe(false);
      expect(overviewIdSite(wrapper)).toEqual('all');

      // the discarded toggles no longer hold back the next switch
      await scopeField(wrapper).vm.$emit('update:modelValue', 'site');
      await wrapper.findComponent(SiteSelector).vm.$emit('update:modelValue', { id: 3, name: 'Site 3' });
      await flushPromises();

      expect(wrapper.find('.matomoModalStub').exists()).toBe(false);
      expect(overviewIdSite(wrapper)).toEqual('3');
    });

    it('stays on the website and asks to confirm their save there', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();
      await wrapper.find('.complianceUnsavedChangesSave').trigger('click');
      await flushPromises();

      expect(wrapper.find('.matomoModalStub').exists()).toBe(false);
      expect(scopeField(wrapper).props('modelValue')).toEqual('site');
      expect(overviewIdSite(wrapper)).toEqual('2');
      expect(openSaveConfirmation).toHaveBeenCalledTimes(1);
    });

    it('cannot save them from the prompt while their settings load again', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });
      const overview = wrapper.findComponent({ name: 'GranularComplianceOverview' });
      const saveButton = () => wrapper.find('.complianceUnsavedChangesSave');

      // e.g. the reload started once hybrid tracking has been saved
      await overview.vm.$emit('loadStateChange', 'loading');
      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();

      expect(saveButton().attributes('disabled')).toBeDefined();
      expect(wrapper.find('.complianceUnsavedChangesLoadFailed').exists()).toBe(false);

      await overview.vm.$emit('loadStateChange', 'loaded');
      expect(saveButton().attributes('disabled')).toBeUndefined();
    });

    it('explains why they cannot be saved from the prompt once their settings failed to load', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await wrapper.findComponent({ name: 'GranularComplianceOverview' })
        .vm.$emit('loadStateChange', 'failed');
      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();

      expect(wrapper.find('.complianceUnsavedChangesSave').attributes('disabled')).toBeDefined();
      expect(wrapper.find('.complianceUnsavedChangesLoadFailed').text())
        .toEqual('PrivacyManager_ComplianceUnsavedChangesLoadFailed');
      // they can still be discarded
      await wrapper.find('.complianceUnsavedChangesDiscard').trigger('click');
      await flushPromises();
      expect(overviewIdSite(wrapper)).toEqual('all');
    });

    it('switches right away once they have been saved', async () => {
      const wrapper = await createWrapperWithUnsavedChanges({ idSite: '2', complianceScope: 'site' });

      await wrapper.findComponent({ name: 'GranularComplianceOverview' })
        .vm.$emit('unsavedChanges', false);
      await scopeField(wrapper).vm.$emit('update:modelValue', 'all');
      await flushPromises();

      expect(wrapper.find('.matomoModalStub').exists()).toBe(false);
      expect(overviewIdSite(wrapper)).toEqual('all');
    });
  });
});
