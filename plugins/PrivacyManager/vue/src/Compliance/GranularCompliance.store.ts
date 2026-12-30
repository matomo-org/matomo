/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import {
  computed,
  ComputedRef,
  DeepReadonly,
  reactive,
  readonly,
} from 'vue';
import { AjaxHelper, translate } from 'CoreHome';

export interface PolicySetting {
  id: string;
  name: string;
  whatItDoes: string;
  impact: string;
  status: string;
  enforced: boolean | null;
  toggleable: boolean;
  section: string;
}

export interface PolicySettingsPayload {
  policy: string;
  title: string;
  description: string;
  configControlled: boolean;
  policyEnforced: boolean;
  // 'all' or 'site' while the policy is on as a whole for that scope, null otherwise or
  // when the config file sets the policy
  wholePolicyActive: 'all' | 'site' | null;
  settings: PolicySetting[];
}

interface GranularComplianceStoreState {
  idSite: string | null;
  loading: boolean;
  saving: boolean;
  turningOffWholePolicy: boolean;
  description: string;
  configControlled: boolean;
  policyEnforced: boolean;
  wholePolicyActive: 'all' | 'site' | null;
  settings: PolicySetting[];
  localEnforced: Record<string, boolean>;
  fetchError: string | null;
  saveError: string | null;
  saveSuccess: boolean;
}

export interface GranularComplianceStore {
  state: DeepReadonly<GranularComplianceStoreState>;
  dirtySettingIds: ComputedRef<string[]>;
  canTurnOffWholePolicy: ComputedRef<boolean>;
  setIdSite: (idSite: string) => void;
  reload: () => void;
  toggleSetting: (settingId: string) => void;
  enforceAll: () => void;
  save: (password: string) => void;
  turnOffWholePolicy: (password: string) => void;
}

export function createGranularComplianceStore(policy: string): GranularComplianceStore {
  const state = reactive<GranularComplianceStoreState>({
    idSite: null,
    loading: false,
    saving: false,
    turningOffWholePolicy: false,
    description: '',
    configControlled: false,
    policyEnforced: false,
    wholePolicyActive: null,
    settings: [],
    localEnforced: {},
    fetchError: null,
    saveError: null,
    saveSuccess: false,
  });

  const dirtySettingIds = computed(
    () => state.settings
      .filter((s) => s.toggleable && state.localEnforced[s.id] !== !!s.enforced)
      .map((s) => s.id),
  );

  // Turning the policy off for one website also turns it off for all of them when it is on
  // for all websites (CompliancePolicy::setActiveStatus()), so a website only offers to turn
  // off what was turned on for it alone.
  const canTurnOffWholePolicy = computed(
    () => !!state.wholePolicyActive
      && (state.idSite === 'all') === (state.wholePolicyActive === 'all'),
  );

  function applyPayload(payload: PolicySettingsPayload, keepLocalChanges = false) {
    // toggles changed but not saved yet, which a reload must not throw away
    const pendingEnforced: Record<string, boolean> = {};
    if (keepLocalChanges) {
      dirtySettingIds.value.forEach((settingId) => {
        pendingEnforced[settingId] = state.localEnforced[settingId];
      });
    }

    state.description = payload.description;
    state.configControlled = payload.configControlled;
    state.policyEnforced = payload.policyEnforced;
    state.wholePolicyActive = payload.wholePolicyActive ?? null;
    state.settings = payload.settings;

    const localEnforced: Record<string, boolean> = {};
    payload.settings.forEach((setting) => {
      if (setting.toggleable) {
        localEnforced[setting.id] = setting.id in pendingEnforced
          ? pendingEnforced[setting.id]
          : !!setting.enforced;
      }
    });
    state.localEnforced = localEnforced;
  }

  function fetchSettings(keepLocalChanges = false) {
    if (!state.idSite) {
      return;
    }

    // guard against out-of-order responses when the site changes mid-request
    const requestedIdSite = state.idSite;

    state.loading = true;
    state.fetchError = null;
    AjaxHelper.fetch<PolicySettingsPayload>(
      {
        idSite: requestedIdSite,
        compliancePolicy: policy,
        method: 'PrivacyManager.getCompliancePolicySettings',
      },
      {
        createErrorNotification: false,
      },
    ).then((payload) => {
      if (state.idSite === requestedIdSite) {
        applyPayload(payload, keepLocalChanges);
      }
    }).catch((error) => {
      if (state.idSite === requestedIdSite) {
        state.fetchError = error.message || error;
      }
    }).finally(() => {
      if (state.idSite === requestedIdSite) {
        state.loading = false;
      }
    });
  }

  function setIdSite(idSite: string) {
    state.idSite = idSite;
    state.saveError = null;
    state.saveSuccess = false;
    fetchSettings();
  }

  // fetches the texts again, e.g. once hybrid tracking changes them, and keeps unsaved toggles
  function reload() {
    // a reload answered before an ongoing save would bring the values from before it back
    if (state.saving) {
      return;
    }

    fetchSettings(true);
  }

  function toggleSetting(settingId: string) {
    if (state.configControlled || !(settingId in state.localEnforced)) {
      return;
    }

    state.localEnforced[settingId] = !state.localEnforced[settingId];
    state.saveSuccess = false;
  }

  function enforceAll() {
    if (state.configControlled) {
      return;
    }

    state.settings.forEach((setting) => {
      if (setting.toggleable) {
        state.localEnforced[setting.id] = true;
      }
    });
  }

  function save(password: string) {
    const settingValues: Record<string, number> = {};
    dirtySettingIds.value.forEach((settingId) => {
      settingValues[settingId] = state.localEnforced[settingId] ? 1 : 0;
    });

    if (!Object.keys(settingValues).length) {
      return;
    }

    // guard against applying a save response after the site changed mid-request
    const requestedIdSite = state.idSite;

    state.saving = true;
    state.saveError = null;
    state.saveSuccess = false;
    AjaxHelper.post<PolicySettingsPayload>(
      {
        idSite: requestedIdSite,
        compliancePolicy: policy,
        method: 'PrivacyManager.setCompliancePolicySettings',
      },
      {
        settingValues,
        passwordConfirmation: password,
      },
      {
        createErrorNotification: false,
      },
    ).then((payload) => {
      if (state.idSite === requestedIdSite) {
        applyPayload(payload);
        state.saveSuccess = true;
      }
    }).catch((error) => {
      if (state.idSite === requestedIdSite) {
        state.saveError = error.message || error;
      }
    }).finally(() => {
      state.saving = false;
    });
  }

  // The state shown may be stale: turning the policy off for one website also turns it off for
  // all websites if it got turned on for all of them since, so it is checked again first, and the
  // server refuses it too.
  function turnOffWholePolicy(password: string) {
    if (state.configControlled || !canTurnOffWholePolicy.value) {
      return;
    }

    const requestedIdSite = state.idSite;
    const shownWholePolicyActive = state.wholePolicyActive;
    let refreshed = false;
    let posted = false;

    state.saving = true;
    state.turningOffWholePolicy = true;
    state.saveError = null;
    state.saveSuccess = false;
    AjaxHelper.fetch<PolicySettingsPayload>(
      {
        idSite: requestedIdSite,
        compliancePolicy: policy,
        method: 'PrivacyManager.getCompliancePolicySettings',
      },
      {
        createErrorNotification: false,
      },
    ).then((payload) => {
      if (state.idSite !== requestedIdSite) {
        return null;
      }

      if ((payload.wholePolicyActive ?? null) !== shownWholePolicyActive) {
        applyPayload(payload, true);
        refreshed = true;
        state.saveError = translate('PrivacyManager_ComplianceWholePolicyChanged');
        return null;
      }

      posted = true;
      return AjaxHelper.post<boolean>(
        {
          idSite: requestedIdSite,
          complianceType: policy,
          enforce: 0,
          failIfOnForAllWebsites: 1,
          method: 'PrivacyManager.setComplianceStatus',
        },
        {
          passwordConfirmation: password,
        },
        {
          createErrorNotification: false,
        },
      ).then(() => {
        if (state.idSite === requestedIdSite) {
          state.saveSuccess = true;
        }
      });
    }).catch((error) => {
      if (state.idSite === requestedIdSite) {
        state.saveError = error.message || error;
      }
    }).finally(() => {
      state.saving = false;
      state.turningOffWholePolicy = false;
      const otherSite = state.idSite !== requestedIdSite;

      // a website picked while the turn-off was saved may have been loaded before it
      if ((!otherSite && !refreshed) || (otherSite && posted)) {
        fetchSettings(true);
      }
    });
  }

  const publicState = readonly(state) as DeepReadonly<GranularComplianceStoreState>;

  return {
    state: publicState,
    dirtySettingIds,
    canTurnOffWholePolicy,
    setIdSite,
    reload,
    toggleSetting,
    enforceAll,
    save,
    turnOffWholePolicy,
  };
}
