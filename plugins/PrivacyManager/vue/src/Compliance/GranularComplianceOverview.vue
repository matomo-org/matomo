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
        :disabled="!hasUnsavedChanges"
        :saving="state.saving"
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
            :disabled="!hasUnsavedChanges"
            :saving="state.saving"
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
              <p v-if="isAllWebsites && rawDataRetentionDays">
                {{ translate(
                  'PrivacyManager_ComplianceEnforceRetentionAndDeletionConfirmBody',
                  `${rawDataRetentionDays}`,
                ) }}
              </p>
              <p v-else>{{ translate('PrivacyManager_ComplianceEnforceRetentionConfirmBody') }}</p>
            </template>
          </PasswordConfirmation>
        </template>
      </template>
    </template>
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
import { ActivityIndicator, ContentBlock } from 'CoreHome';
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
    // what enforcing the raw data retention for all websites deletes raw data after, null when
    // that leaves the deletion settings alone
    rawDataRetentionDays: {
      type: Number,
      default: null,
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
    // the deletion of old raw data is instance wide, so only an all websites save turns it on
    const isAllWebsites = computed(() => props.idSite === 'all');
    // raw data retention caps how long raw data may be kept, and enforcing it for all websites
    // also turns on the deletion of old raw data. save() posts changed settings only, so ask
    // for the acknowledgement when this save turns enforcement on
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
      toggleableSettings,
      externalSettings,
      hasUnsavedChanges,
      canSave,
      rawDataRetentionBeingEnabled,
      isAllWebsites,
      showPasswordConfirmation: ref(false),
    };
  },
});
</script>
