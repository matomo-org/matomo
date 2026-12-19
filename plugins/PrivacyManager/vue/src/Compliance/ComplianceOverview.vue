<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <ContentBlock :content-title="title">
  <p v-html="$sanitize(description)" />
    <ActivityIndicator :loading="state.loading"/>
    <template v-if="!state.loading">
      <div v-if="state.fetchComplianceError" class="notification system notification-error">
          {{ translate('General_ErrorTryAgain') }}
          {{ translate('General_ExceptionContactSupportGeneric', ['','']) }}
      </div>
      <template v-else>
        <ComplianceTable
          :results="state.complianceRequirements"
        />
        <template v-if="!state.complianceConfigControlled">
          <Field
            uicontrol="checkbox"
            :name="'site-' + idSite + '-' + complianceType +  '-enableFeature'"
            :title="translate('PrivacyManager_ComplianceEnforceCheckboxIntro')"
            :introduction="translate('PrivacyManager_ComplianceEnforceCheckboxTitle')"
            :inline-help="translate('PrivacyManager_ComplianceEnforceCheckboxHelp')"
            v-model="shouldEnforceComplianceMode"
          />
          <div v-if="state.saveComplianceError" class="notification system notification-error">
              {{ translate('General_ErrorTryAgain') }}
              {{ translate('General_ExceptionContactSupportGeneric', ['','']) }}
          </div>
          <SaveButton
            :class="'site-' + idSite + '-' + complianceType +  '-save'"
            @confirm="showPasswordConfirmation = true"
            :value="translate('General_Save')"
          />
          <PasswordConfirmation
            :model-value="showPasswordConfirmation"
            :passwordFieldId="'password' + complianceType"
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
  computed, defineComponent, watch, ref,
} from 'vue';
import { ActivityIndicator, ContentBlock } from 'CoreHome';
import { Field, PasswordConfirmation, SaveButton } from 'CorePluginsAdmin';
import { createComplianceStore } from './Compliance.store';
import ComplianceTable from './ComplianceTable.vue';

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
    description: {
      type: String,
      required: true,
    },
    // bumped by the page when the requirement notes must be fetched again
    reloadCount: {
      type: Number,
      default: 0,
    },
  },
  components: {
    PasswordConfirmation,
    SaveButton,
    Field,
    ActivityIndicator,
    ComplianceTable,
    ContentBlock,
  },
  methods: {
    saveSettings(password: string) {
      this.saveComplianceStatus(this.shouldEnforceComplianceMode, password);
      this.showPasswordConfirmation = false;
    },
    resetSave() {
      this.showPasswordConfirmation = false;
    },
  },
  setup(props) {
    const store = createComplianceStore(props.complianceType);
    store.setIdSite(props.idSite);

    // mirror store.complianceModeEnforced into a local writable ref
    const shouldEnforceComplianceMode = ref(false);
    // keep local ref in sync with store (on first load and any later fetches)
    watch(
      () => store.state.complianceModeEnforced,
      (val) => { shouldEnforceComplianceMode.value = val; },
      { immediate: true },
    );

    // the deletion of old raw data is instance wide, so only an all websites save turns it on
    const isAllWebsites = computed(() => props.idSite === 'all');
    // enforcing the policy caps how long raw data may be kept, and for all websites also turns
    // on the deletion of old raw data, so ask for the acknowledgement when this save turns
    // enforcement on, and not when it is already on
    const rawDataRetentionBeingEnabled = computed(
      () => shouldEnforceComplianceMode.value && !store.state.complianceModeEnforced,
    );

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

    return {
      state: store.state,
      saveComplianceStatus: store.saveComplianceStatus,
      shouldEnforceComplianceMode,
      rawDataRetentionBeingEnabled,
      isAllWebsites,
      showPasswordConfirmation: ref(false),
    };
  },
});
</script>
