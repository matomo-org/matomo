/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

vi.mock('CoreHome', () => ({
  AjaxHelper: {
    fetch: vi.fn(),
    post: vi.fn(),
  },
  translate: (key: string) => key,
}));

import { AjaxHelper } from 'CoreHome';
import {
  createGranularComplianceStore,
  PolicySetting,
  PolicySettingsPayload,
} from './GranularCompliance.store';

const fetchMock = vi.mocked(AjaxHelper.fetch);
const postMock = vi.mocked(AjaxHelper.post);

function setting(overrides: Partial<PolicySetting> = {}): PolicySetting {
  return {
    id: 'PrivacyManager.IPAnonymisation',
    name: 'IP Anonymisation Enabled',
    whatItDoes: 'what it does',
    impact: 'impact',
    status: 'non_compliant',
    enforced: false,
    toggleable: true,
    section: 'settings',
    ...overrides,
  };
}

function payload(settings: PolicySetting[], overrides: Partial<PolicySettingsPayload> = {}): PolicySettingsPayload {
  return {
    policy: 'cnil_v1',
    title: 'CNIL',
    description: 'desc',
    configControlled: false,
    policyEnforced: false,
    wholePolicyActive: null,
    settings,
    ...overrides,
  };
}

function flushPromises() {
  return new Promise((resolve) => { setTimeout(resolve, 0); });
}

async function createLoadedStore(
  settings: PolicySetting[],
  overrides: Partial<PolicySettingsPayload> = {},
  idSite = '1',
) {
  fetchMock.mockResolvedValueOnce(payload(settings, overrides));
  const store = createGranularComplianceStore('cnil_v1');
  store.setIdSite(idSite);
  await new Promise(process.nextTick);
  return store;
}

describe('PrivacyManager/GranularCompliance.store', () => {
  beforeEach(() => {
    fetchMock.mockReset();
    postMock.mockReset();
  });

  it('fetches the payload for the site and mirrors toggle state', async () => {
    const store = await createLoadedStore([
      setting({ enforced: true, status: 'enforced' }),
      setting({ id: 'SomePlugin.ManagedElsewhere', toggleable: false, enforced: null, section: 'external' }),
    ]);

    expect(fetchMock).toHaveBeenCalledWith(
      expect.objectContaining({
        method: 'PrivacyManager.getCompliancePolicySettings',
        idSite: '1',
        compliancePolicy: 'cnil_v1',
      }),
      expect.anything(),
    );
    expect(store.state.settings).toHaveLength(2);
    // the granular table renders the policy description from this payload, not from a prop
    expect(store.state.description).toBe('desc');
    expect(store.state.localEnforced['PrivacyManager.IPAnonymisation']).toBe(true);
    // non-toggleable settings never get local toggle state
    expect('SomePlugin.ManagedElsewhere' in store.state.localEnforced).toBe(false);
    expect(store.dirtySettingIds.value).toEqual([]);
  });

  it('tracks dirty settings when a toggle differs from the persisted state', async () => {
    const store = await createLoadedStore([setting({ enforced: false })]);

    store.toggleSetting('PrivacyManager.IPAnonymisation');
    expect(store.dirtySettingIds.value).toEqual(['PrivacyManager.IPAnonymisation']);

    // toggling back clears the dirty state
    store.toggleSetting('PrivacyManager.IPAnonymisation');
    expect(store.dirtySettingIds.value).toEqual([]);
  });

  it('ignores toggles for unknown settings and when config controlled', async () => {
    const store = await createLoadedStore(
      [setting({ enforced: true })],
      { configControlled: true, policyEnforced: true },
    );

    store.toggleSetting('PrivacyManager.IPAnonymisation');
    store.toggleSetting('PrivacyManager.DoesNotExist');

    expect(store.dirtySettingIds.value).toEqual([]);
  });

  it('enforceAll only flips local toggles and does not call the API', async () => {
    const store = await createLoadedStore([
      setting({ id: 'A.One', enforced: false }),
      setting({ id: 'B.Two', enforced: false }),
      setting({ id: 'C.External', toggleable: false, enforced: null, section: 'external' }),
    ]);

    store.enforceAll();

    expect(store.state.localEnforced['A.One']).toBe(true);
    expect(store.state.localEnforced['B.Two']).toBe(true);
    expect(store.dirtySettingIds.value).toEqual(['A.One', 'B.Two']);
    expect(postMock).not.toHaveBeenCalled();
  });

  it('save submits only the dirty settings and replaces state from the response', async () => {
    const store = await createLoadedStore([
      setting({ id: 'A.One', enforced: false }),
      setting({ id: 'B.Two', enforced: true }),
    ]);

    store.toggleSetting('A.One');
    postMock.mockResolvedValueOnce(payload([
      setting({ id: 'A.One', enforced: true, status: 'enforced' }),
      setting({ id: 'B.Two', enforced: true, status: 'enforced' }),
    ], { policyEnforced: true }));

    store.save('secret');
    await new Promise(process.nextTick);

    expect(postMock).toHaveBeenCalledWith(
      expect.objectContaining({ method: 'PrivacyManager.setCompliancePolicySettings' }),
      expect.objectContaining({
        settingValues: { 'A.One': 1 },
        passwordConfirmation: 'secret',
      }),
      expect.anything(),
    );
    expect(store.state.policyEnforced).toBe(true);
    expect(store.state.localEnforced['A.One']).toBe(true);
    expect(store.dirtySettingIds.value).toEqual([]);
    expect(store.state.saveSuccess).toBe(true);
  });

  it('clears the save success notification on the next toggle', async () => {
    const store = await createLoadedStore([
      setting({ id: 'A.One', enforced: false }),
    ]);

    store.toggleSetting('A.One');
    postMock.mockResolvedValueOnce(payload([
      setting({ id: 'A.One', enforced: true, status: 'enforced' }),
    ], { policyEnforced: true }));

    store.save('secret');
    await new Promise(process.nextTick);
    expect(store.state.saveSuccess).toBe(true);

    store.toggleSetting('A.One');
    expect(store.state.saveSuccess).toBe(false);
  });

  it('save without dirty settings is a no-op', async () => {
    const store = await createLoadedStore([setting()]);

    store.save('secret');

    expect(postMock).not.toHaveBeenCalled();
  });

  it('keeps local state and records the error when saving fails', async () => {
    const store = await createLoadedStore([setting({ id: 'A.One', enforced: false })]);

    store.toggleSetting('A.One');
    postMock.mockRejectedValueOnce(new Error('nope'));

    store.save('secret');
    await new Promise(process.nextTick);

    expect(store.state.saveError).toBe('nope');
    expect(store.state.saveSuccess).toBe(false);
    expect(store.dirtySettingIds.value).toEqual(['A.One']);
  });

  it('discards stale fetch responses after the site changed', async () => {
    let resolveFirst!: (p: PolicySettingsPayload) => void;
    fetchMock.mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve; }));
    fetchMock.mockResolvedValueOnce(payload([setting({ id: 'B.Two', enforced: true })]));

    const store = createGranularComplianceStore('cnil_v1');
    store.setIdSite('1');
    store.setIdSite('2');
    await new Promise(process.nextTick);

    // the slow response for site 1 arrives last and must be ignored
    resolveFirst(payload([setting({ id: 'A.One' })]));
    await new Promise(process.nextTick);

    expect(store.state.settings[0].id).toBe('B.Two');
  });

  it('fetches the texts again on reload and keeps the toggles not saved yet', async () => {
    const store = await createLoadedStore([
      setting({ id: 'A.One', enforced: false, whatItDoes: 'old' }),
      setting({ id: 'B.Two', enforced: false }),
    ]);
    store.toggleSetting('A.One');
    fetchMock.mockResolvedValueOnce(payload([
      setting({ id: 'A.One', enforced: false, whatItDoes: 'new' }),
      setting({ id: 'B.Two', enforced: true }),
    ]));

    store.reload();
    await new Promise(process.nextTick);

    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(store.state.settings[0].whatItDoes).toBe('new');
    expect(store.state.localEnforced['A.One']).toBe(true);
    expect(store.state.localEnforced['B.Two']).toBe(true);
    expect(store.dirtySettingIds.value).toEqual(['A.One']);
  });

  it('does not reload while a save is in progress', async () => {
    const store = await createLoadedStore([setting({ id: 'A.One', enforced: false })]);
    postMock.mockReturnValueOnce(new Promise(() => {}));

    store.toggleSetting('A.One');
    store.save('secret');
    store.reload();

    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('records the error when fetching fails', async () => {
    fetchMock.mockRejectedValueOnce(new Error('offline'));
    const store = createGranularComplianceStore('cnil_v1');

    store.setIdSite('1');
    await new Promise(process.nextTick);

    expect(store.state.fetchError).toBe('offline');
    expect(store.state.loading).toBe(false);
  });
  it('offers to turn off a policy on as a whole for the website it was turned on for', async () => {
    const store = await createLoadedStore([setting()], { wholePolicyActive: 'site' });

    expect(store.state.wholePolicyActive).toBe('site');
    expect(store.canTurnOffWholePolicy.value).toBe(true);
  });

  it('offers to turn off a policy on for all websites only while configuring all websites', async () => {
    const fromWebsite = await createLoadedStore([setting()], { wholePolicyActive: 'all' });
    expect(fromWebsite.canTurnOffWholePolicy.value).toBe(false);

    // turning it off for one website would turn it off for all of them
    fromWebsite.turnOffWholePolicy('pw');
    expect(postMock).not.toHaveBeenCalled();

    const fromAllWebsites = await createLoadedStore([setting()], { wholePolicyActive: 'all' }, 'all');
    expect(fromAllWebsites.canTurnOffWholePolicy.value).toBe(true);
  });

  it('turns the whole policy off for the website and fetches the settings again', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'site' });
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'site' }));
    postMock.mockResolvedValueOnce(false);
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: false })]));

    store.turnOffWholePolicy('pw');
    // told apart from a save, so the save buttons do not show a save in progress
    expect(store.state.turningOffWholePolicy).toBe(true);
    await flushPromises();

    expect(store.state.turningOffWholePolicy).toBe(false);
    expect(postMock).toHaveBeenCalledWith(
      expect.objectContaining({
        method: 'PrivacyManager.setComplianceStatus',
        idSite: '1',
        complianceType: 'cnil_v1',
        enforce: 0,
        failIfOnForAllWebsites: 1,
      }),
      { passwordConfirmation: 'pw' },
      expect.anything(),
    );
    expect(fetchMock).toHaveBeenCalledTimes(3);
    expect(store.state.wholePolicyActive).toBeNull();
    expect(store.state.saveSuccess).toBe(true);
  });

  it('does not turn the policy off for a website once it is on for all websites', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'site' });
    // turned on for all websites after the page was loaded, e.g. through the HTTP API
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'all' }));

    store.turnOffWholePolicy('pw');
    await flushPromises();

    expect(postMock).not.toHaveBeenCalled();
    expect(store.state.wholePolicyActive).toBe('all');
    expect(store.canTurnOffWholePolicy.value).toBe(false);
    expect(store.state.saving).toBe(false);
    expect(store.state.saveSuccess).toBe(false);
    expect(store.state.saveError).toBe('PrivacyManager_ComplianceWholePolicyChanged');
  });

  it('does not turn the policy off once another website is selected', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'site' });
    let answerRefetch: (value: PolicySettingsPayload) => void = () => undefined;
    fetchMock.mockReturnValueOnce(new Promise((resolve) => { answerRefetch = resolve; }));
    fetchMock.mockResolvedValueOnce(payload([setting()], {}));

    store.turnOffWholePolicy('pw');
    store.setIdSite('2');
    answerRefetch(payload([setting({ enforced: true })], { wholePolicyActive: 'site' }));
    await flushPromises();

    expect(postMock).not.toHaveBeenCalled();
    expect(store.state.idSite).toBe('2');
    expect(store.state.wholePolicyActive).toBeNull();
    expect(store.state.saveError).toBeNull();
  });

  it('fetches the settings of a website selected while the policy was being turned off', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'all' }, 'all');
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'all' }));
    let answerPost: (value: boolean) => void = () => undefined;
    postMock.mockReturnValueOnce(new Promise((resolve) => { answerPost = resolve; }));
    // loaded before the turn-off was saved, so it still shows the policy on for all websites
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'all' }));
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: false })]));

    store.turnOffWholePolicy('pw');
    await flushPromises();
    store.setIdSite('2');
    await flushPromises();
    expect(store.state.wholePolicyActive).toBe('all');

    answerPost(false);
    await flushPromises();

    expect(fetchMock).toHaveBeenCalledTimes(4);
    expect(fetchMock).toHaveBeenLastCalledWith(expect.objectContaining({ idSite: '2' }), expect.anything());
    expect(store.state.wholePolicyActive).toBeNull();
  });

  it('does not turn the policy off when its state cannot be fetched again', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'site' });
    fetchMock.mockRejectedValueOnce(new Error('offline'));
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'site' }));

    store.turnOffWholePolicy('pw');
    await flushPromises();

    expect(postMock).not.toHaveBeenCalled();
    expect(store.state.saveError).toBe('offline');
    expect(store.state.saving).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });

  it('does not turn the policy off while the config file sets it', async () => {
    const store = await createLoadedStore(
      [setting({ enforced: true })],
      { configControlled: true, wholePolicyActive: 'site' },
    );

    store.turnOffWholePolicy('pw');

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(postMock).not.toHaveBeenCalled();
  });

  it('keeps unsaved toggles once the policy is turned off', async () => {
    const other = 'PrivacyManager.ReportRetention';
    const settings = [setting({ enforced: true }), setting({ id: other, enforced: false })];
    const store = await createLoadedStore(settings, { wholePolicyActive: 'site' });
    store.toggleSetting(other);
    fetchMock.mockResolvedValueOnce(payload(settings, { wholePolicyActive: 'site' }));
    postMock.mockResolvedValueOnce(false);
    fetchMock.mockResolvedValueOnce(payload([
      setting({ enforced: false }),
      setting({ id: other, enforced: false }),
    ]));

    store.turnOffWholePolicy('pw');
    await flushPromises();

    expect(store.state.saveSuccess).toBe(true);
    expect(store.state.localEnforced[other]).toBe(true);
    expect(store.dirtySettingIds.value).toEqual([other]);
  });

  it('records the error and fetches the settings again when turning the policy off fails', async () => {
    const store = await createLoadedStore([setting({ enforced: true })], { wholePolicyActive: 'site' });
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'site' }));
    postMock.mockRejectedValueOnce(new Error('nope'));
    fetchMock.mockResolvedValueOnce(payload([setting({ enforced: true })], { wholePolicyActive: 'site' }));

    store.turnOffWholePolicy('pw');
    await flushPromises();

    expect(store.state.saveError).toBe('nope');
    expect(store.state.saveSuccess).toBe(false);
    expect(store.state.saving).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(3);
    expect(store.state.wholePolicyActive).toBe('site');
  });

  it('does not turn anything off when no policy is on as a whole', async () => {
    const store = await createLoadedStore([setting()]);

    store.turnOffWholePolicy('pw');

    expect(postMock).not.toHaveBeenCalled();
  });
});
