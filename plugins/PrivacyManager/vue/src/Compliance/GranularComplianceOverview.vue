<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    class="granularComplianceSaveNotifications"
    ref="saveNotifications"
    v-if="state.saveError || state.saveSuccess"
  >
    <div v-if="state.saveError" class="notification system notification-error">
      {{ state.saveError }}
    </div>
    <div v-if="state.saveSuccess" class="notification system notification-success">
      {{ translate('PrivacyManager_ComplianceSettingsSaved') }}
    </div>
  </div>
  <ContentBlock :content-title="title">
    <div class="granularComplianceHeaderActions" v-if="canSave">
      <SaveButton
        :class="'granularCompliance-' + complianceType + '-save-top'"
        :disabled="!hasUnsavedChanges || state.turningOffWholePolicy"
        :saving="state.saving && !state.turningOffWholePolicy"
        @confirm="showPasswordConfirmation = true"
      />
    </div>
    <p v-if="state.description" v-html="$sanitize(state.description)" />
    <ActivityIndicator :loading="state.loading"/>
    <template v-if="!state.loading">
      <div v-if="state.fetchError" class="notification system notification-error">
          {{ translate('General_ErrorTryAgain') }}
          {{ translate('General_ExceptionContactSupportGeneric', ['','']) }}
      </div>
      <template v-else>
        <div
          class="notification system notification-warning granularComplianceWholePolicy"
          v-if="state.wholePolicyActive && canSave"
        >
          <p>{{ wholePolicyNotice }}</p>
          <button
            type="button"
            class="btn granularComplianceWholePolicyTurnOff"
            v-if="canTurnOffWholePolicy"
            :disabled="state.saving || state.loading"
            @click="showWholePolicyPasswordConfirmation = true"
          >
            {{ translate('PrivacyManager_ComplianceWholePolicyTurnOff') }}
          </button>
        </div>
        <div class="granularComplianceEnforceAll" v-if="canSave">
          <div class="granularComplianceEnforceAllText">
            <h3>{{ translate('PrivacyManager_ComplianceEnforceAllTitle') }}</h3>
            <p>{{ translate(
              'PrivacyManager_ComplianceCNILEnforceAllDescription',
              translate('PrivacyManager_ComplianceManagedOutsideTitle'),
            ) }}</p>
          </div>
          <button
            type="button"
            class="btn granularComplianceEnforceAllButton"
            :disabled="state.saving || state.loading"
            @click="enforceAll()"
          >
            {{ translate('PrivacyManager_ComplianceEnforceAllSettings') }}
          </button>
        </div>
        <GranularComplianceTable
          :settings="toggleableSettings"
          :local-enforced="state.localEnforced"
          :dirty-setting-ids="dirtySettingIds"
          :disabled="state.configControlled || state.saving"
          @toggle="toggleSetting($event)"
        />
        <h3 class="granularComplianceExternalTitle">
          {{ translate('PrivacyManager_ComplianceManagedOutsideTitle') }}
        </h3>
        <GranularComplianceTable
          :settings="externalSettings"
          :show-toggles="false"
        />
        <template v-if="canSave">
          <SaveButton
            :class="'granularCompliance-' + complianceType + '-save'"
            :disabled="!hasUnsavedChanges || state.turningOffWholePolicy"
            :saving="state.saving && !state.turningOffWholePolicy"
            @confirm="showPasswordConfirmation = true"
          />
          <PasswordConfirmation
            :model-value="showPasswordConfirmation"
            :passwordFieldId="'passwordGranular' + complianceType"
            :require-delete-confirmation="rawDataRetentionBeingEnabled"
            @confirmed="saveSettings"
            @aborted="resetSave"
          >
            <template v-if="rawDataRetentionBeingEnabled">
              <h2>{{ translate('PrivacyManager_ComplianceEnforceRetentionConfirmTitle') }}</h2>
              <p>{{ translate('PrivacyManager_ComplianceEnforceRetentionConfirmBody') }}</p>
            </template>
          </PasswordConfirmation>
        </template>
      </template>
    </template>
    <!-- outside the notice, whose link styles would apply to its buttons, and outside the
         loading block, so a reload does not unmount it while it is open -->
    <PasswordConfirmation
      v-if="canSave"
      :model-value="showWholePolicyPasswordConfirmation"
      :passwordFieldId="'passwordWholePolicy' + complianceType"
      @confirmed="turnOffWholePolicyConfirmed"
      @aborted="showWholePolicyPasswordConfirmation = false"
    >
      <h2>{{ translate('PrivacyManager_ComplianceWholePolicyTurnOff') }}</h2>
      <p>{{ translate(
        'PrivacyManager_ComplianceWholePolicyTurnOffConfirm',
        translate('PrivacyManager_ComplianceEnforceAllSettings'),
      ) }}</p>
    </PasswordConfirmation>
  </ContentBlock>
</template>

<script lang="ts">
import {
  computed,
  defineComponent,
  nextTick,
  ref,
  watch,
} from 'vue';
import { ActivityIndicator, ContentBlock, translate } from 'CoreHome';
import { PasswordConfirmation, SaveButton } from 'CorePluginsAdmin';
import { createGranularComplianceStore } from './GranularCompliance.store';
import GranularComplianceTable from './GranularComplianceTable.vue';

// the id shape comes from PolicyComparisonTrait::getPolicySettingId(): the plugin name, a
// dot, and the setting class' short name
const RAW_DATA_RETENTION_SETTING_ID = 'PrivacyManager.ReportRetention';

export default defineComponent({
  props: {
    idSite: {
      type: String,
      required: true,
    },
    complianceType: {
      type: String,
      required: true,
    },
    title: {
      type: String,
      required: true,
    },
    // bumped by the page when the setting texts must be fetched again
    reloadCount: {
      type: Number,
      default: 0,
    },
  },
  components: {
    ActivityIndicator,
    ContentBlock,
    GranularComplianceTable,
    PasswordConfirmation,
    SaveButton,
  },
  methods: {
    saveSettings(password: string) {
      this.save(password);
      this.showPasswordConfirmation = false;
    },
    resetSave() {
      this.showPasswordConfirmation = false;
    },
    turnOffWholePolicyConfirmed(password: string) {
      this.turnOffWholePolicy(password);
      this.showWholePolicyPasswordConfirmation = false;
    },
  },
  setup(props) {
    const store = createGranularComplianceStore(props.complianceType);

    watch(
      () => props.idSite,
      (newSite) => {
        if (newSite) {
          store.setIdSite(newSite);
        }
      },
      { immediate: true },
    );

    watch(() => props.reloadCount, () => store.reload());

    const toggleableSettings = computed(
      () => store.state.settings.filter((s) => s.section === 'settings'),
    );
    const externalSettings = computed(
      () => store.state.settings.filter((s) => s.section === 'external'),
    );
    const hasUnsavedChanges = computed(() => store.dirtySettingIds.value.length > 0);
    const canSave = computed(() => !store.state.configControlled);
    const wholePolicyNotice = computed(() => {
      if (store.state.wholePolicyActive === 'site') {
        return translate('PrivacyManager_ComplianceWholePolicyActiveWebsite', props.title);
      }
      if (store.canTurnOffWholePolicy.value) {
        return translate('PrivacyManager_ComplianceWholePolicyActiveAllWebsites', props.title);
      }
      return translate('PrivacyManager_ComplianceWholePolicyActiveAllWebsitesFromWebsite', props.title);
    });
    // raw data retention caps how long raw data may be kept. Whether that cap purges
    // anything is gated separately on delete_logs_enable. save() posts changed settings
    // only, so ask for the acknowledgement when this save turns enforcement on
    const rawDataRetentionBeingEnabled = computed(
      () => !!store.state.localEnforced[RAW_DATA_RETENTION_SETTING_ID]
        && store.dirtySettingIds.value.includes(RAW_DATA_RETENTION_SETTING_ID),
    );

    // the save buttons can sit far below the notification area, so bring the
    // outcome of a save into view once it is rendered
    const saveNotifications = ref<HTMLElement | null>(null);
    watch(
      () => [store.state.saveError, store.state.saveSuccess] as const,
      ([saveError, saveSuccess]) => {
        if (saveError || saveSuccess) {
          nextTick(() => {
            saveNotifications.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
          });
        }
      },
    );

    return {
      saveNotifications,
      state: store.state,
      dirtySettingIds: store.dirtySettingIds,
      toggleSetting: store.toggleSetting,
      enforceAll: store.enforceAll,
      save: store.save,
      turnOffWholePolicy: store.turnOffWholePolicy,
      canTurnOffWholePolicy: store.canTurnOffWholePolicy,
      wholePolicyNotice,
      toggleableSettings,
      externalSettings,
      hasUnsavedChanges,
      canSave,
      rawDataRetentionBeingEnabled,
      showPasswordConfirmation: ref(false),
      showWholePolicyPasswordConfirmation: ref(false),
    };
  },
});
</script>
