<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <h2>
    <EnrichedHeadline>{{ translate('PrivacyManager_Compliance') }}</EnrichedHeadline>
  </h2>

  <div class="complianceScope">
    <Field
      uicontrol="radio"
      name="complianceScope"
      :title="translate('PrivacyManager_ComplianceApplySettingsTo')"
      :options="scopeOptions"
      v-model="scope"
    />

    <div
      class="complianceScopeSite"
      v-if="isSingleWebsiteScope"
    >
      <SiteSelector
        id="complianceSite"
        :switch-site-on-select="false"
        :show-selected-site="true"
        :show-all-sites-item="false"
        :placeholder="translate('PrivacyManager_SelectWebsite')"
        v-model="site"
      />
    </div>

    <p class="complianceScopeOverrideNote">
      {{ translate('PrivacyManager_ComplianceScopeOverrideNote') }}
    </p>
    <p
      class="complianceScopeNotice"
      v-if="scopeNotice"
    >
      {{ scopeNotice }}
    </p>
  </div>

  <template v-if="siteId">
    <HybridTracking
      v-if="hybridTrackingEnabled"
      :id-site="siteId"
      @saved="reloadPolicies"
    />
    <template v-if="granularComplianceEnabled">
      <GranularComplianceOverview
        v-for="type in complianceTypes"
        :key="type.id"
        ref="granularOverviews"
        :id-site="siteId"
        :compliance-type="type.id"
        :title="type.title"
        :reload-count="policiesReloadCount"
        @unsaved-changes="unsavedPolicies[type.id] = $event"
        @load-state-change="policyLoadStates[type.id] = $event"
      />
    </template>
    <template v-else>
      <ComplianceOverview
        v-for="type in complianceTypes"
        :key="type.id"
        :id-site="siteId"
        :compliance-type="type.id"
        :title="type.title"
        :description="type.description"
        :reload-count="policiesReloadCount"
      />
    </template>
  </template>

  <MatomoModal
    :model-value="showUnsavedChangesPrompt"
    classes="complianceUnsavedChangesPrompt"
    :aria-label="translate('PrivacyManager_ComplianceUnsavedChangesTitle')"
    @update:model-value="cancelSwitch()"
  >
    <h2>{{ translate('PrivacyManager_ComplianceUnsavedChangesTitle') }}</h2>
    <p>{{ translate('PrivacyManager_ComplianceUnsavedChangesDescription', appliedScopeName) }}</p>
    <p
      class="complianceUnsavedChangesLoadFailed"
      v-if="unsavedPolicyLoadState === 'failed'"
    >{{ translate('PrivacyManager_ComplianceUnsavedChangesLoadFailed') }}</p>
    <template #footer>
      <button
        type="button"
        class="btn complianceUnsavedChangesSave"
        :disabled="unsavedPolicyLoadState !== 'loaded'"
        @click="saveBeforeSwitch()"
      >{{ translate('General_Save') }}</button>
      <button
        type="button"
        class="btn-flat complianceUnsavedChangesDiscard"
        @click="discardAndSwitch()"
      >{{ translate('PrivacyManager_ComplianceUnsavedChangesDiscard') }}</button>
      <button
        type="button"
        class="btn-flat complianceUnsavedChangesCancel"
        @click="cancelSwitch()"
      >{{ translate('General_Cancel') }}</button>
    </template>
  </MatomoModal>
</template>

<script lang="ts">
import {
  computed,
  defineComponent,
  ref,
  onMounted,
  watch,
} from 'vue';
import {
  EnrichedHeadline,
  Matomo,
  MatomoModal,
  MatomoUrl,
  SiteSelector,
  SiteRef,
  translate,
} from 'CoreHome';
import { Field } from 'CorePluginsAdmin';
import { fetchCompliancePolicies, CompliancePolicy } from './Compliance.store';
import ComplianceOverview from './ComplianceOverview.vue';
import GranularComplianceOverview from './GranularComplianceOverview.vue';
import HybridTracking from './HybridTracking.vue';

const SCOPE_ALL_WEBSITES = 'all';
const SCOPE_SINGLE_WEBSITE = 'site';

export default defineComponent({
  props: {
    granularComplianceEnabled: {
      type: Boolean,
      default: false,
    },
    hybridTrackingEnabled: {
      type: Boolean,
      default: false,
    },
  },
  components: {
    EnrichedHeadline,
    ComplianceOverview,
    Field,
    GranularComplianceOverview,
    HybridTracking,
    MatomoModal,
    SiteSelector,
  },
  methods: {
    // keeps the toggles of the website or scope they were made for and asks to save them there
    saveBeforeSwitch() {
      const { unsavedPolicyId } = this;
      const overviews = (this.$refs.granularOverviews || []) as Array<{
        complianceType: string,
        openSaveConfirmation: () => void,
      }>;

      this.cancelSwitch();
      // once this prompt has closed, so the password prompt keeps the focus
      this.$nextTick(() => {
        overviews.find((overview) => overview.complianceType === unsavedPolicyId)
          ?.openSaveConfirmation();
      });
    },
  },
  setup() {
    // every website is configured unless `complianceScope` explicitly asks for the
    // single website in `idSite`. A dedicated parameter is needed because the admin menu
    // always rewrites a menu entry's `idSite` to a numeric site id, so `idSite` on its own
    // cannot tell a deep link to one website apart from ordinary menu navigation.
    const requestedIdSite = MatomoUrl.urlParsed.value.idSite;
    const isSingleWebsiteRequested = MatomoUrl.urlParsed.value.complianceScope
        === SCOPE_SINGLE_WEBSITE
      && !!requestedIdSite
      && `${requestedIdSite}` !== SCOPE_ALL_WEBSITES;

    const scope = ref(
      isSingleWebsiteRequested ? SCOPE_SINGLE_WEBSITE : SCOPE_ALL_WEBSITES,
    );
    const site = ref<SiteRef|null>(isSingleWebsiteRequested ? {
      id: `${requestedIdSite}`,
      name: Matomo.siteName ? Matomo.helper.htmlDecode(Matomo.siteName) : '',
    } : null);

    const scopeOptions = [
      {
        key: SCOPE_ALL_WEBSITES,
        value: translate('General_MultiSitesSummary'),
      },
      {
        key: SCOPE_SINGLE_WEBSITE,
        value: translate('PrivacyManager_ComplianceScopeSingleWebsite'),
      },
    ];

    const isSingleWebsiteScope = computed(() => scope.value === SCOPE_SINGLE_WEBSITE);

    // empty while a single website is being configured but none has been picked yet,
    // which keeps the compliance overviews hidden until the scope is unambiguous
    const selectedSiteId = computed(() => {
      if (!isSingleWebsiteScope.value) {
        return SCOPE_ALL_WEBSITES;
      }

      return site.value?.id != null ? `${site.value.id}` : '';
    });

    // the website or scope the overviews show, which only follows the selection once the
    // toggles not saved yet have been saved or discarded, so they cannot reach another website
    const siteId = ref(selectedSiteId.value);
    const appliedScope = ref(scope.value);
    const appliedSite = ref(site.value);
    const unsavedPolicies = ref<Record<string, boolean>>({});
    const showUnsavedChangesPrompt = ref(false);
    const policyLoadStates = ref<Record<string, string>>({});

    const unsavedPolicyId = computed(
      () => Object.keys(unsavedPolicies.value).find((policyId) => unsavedPolicies.value[policyId]),
    );
    // the prompt can only save once the settings of that policy have loaded, which a reload
    // started by a hybrid tracking save can still be doing, or have failed to do
    const unsavedPolicyLoadState = computed(
      () => (unsavedPolicyId.value && policyLoadStates.value[unsavedPolicyId.value]) || 'loaded',
    );

    const applySelection = () => {
      siteId.value = selectedSiteId.value;
      appliedScope.value = scope.value;
      appliedSite.value = site.value;
      unsavedPolicies.value = {};
    };

    watch(selectedSiteId, (newSiteId) => {
      if (newSiteId === siteId.value) {
        appliedScope.value = scope.value;
        appliedSite.value = site.value;
        return;
      }

      if (Object.values(unsavedPolicies.value).some((unsaved) => unsaved)) {
        showUnsavedChangesPrompt.value = true;
        return;
      }

      applySelection();
    });

    const cancelSwitch = () => {
      showUnsavedChangesPrompt.value = false;
      scope.value = appliedScope.value;
      site.value = appliedSite.value;
    };

    const discardAndSwitch = () => {
      showUnsavedChangesPrompt.value = false;
      applySelection();
    };

    const appliedScopeName = computed(() => {
      if (appliedScope.value !== SCOPE_SINGLE_WEBSITE) {
        return translate('General_MultiSitesSummary');
      }

      return appliedSite.value?.name || '';
    });

    const scopeNotice = computed(() => {
      if (!isSingleWebsiteScope.value) {
        return translate('PrivacyManager_ComplianceScopeAllWebsitesNotice');
      }

      if (!site.value?.name) {
        return '';
      }

      return translate(
        'PrivacyManager_ComplianceScopeSingleWebsiteNotice',
        site.value.name,
      );
    });

    const complianceTypes = ref<CompliancePolicy[]>([]);
    onMounted(async () => {
      complianceTypes.value = await fetchCompliancePolicies();
    });

    // the policy tables describe their settings for consenting visitors only while hybrid tracking
    // is on, so they are fetched again once it is saved
    const policiesReloadCount = ref(0);
    const reloadPolicies = () => {
      policiesReloadCount.value += 1;
    };

    return {
      scope,
      scopeOptions,
      isSingleWebsiteScope,
      scopeNotice,
      site,
      siteId,
      unsavedPolicies,
      showUnsavedChangesPrompt,
      policyLoadStates,
      unsavedPolicyId,
      unsavedPolicyLoadState,
      cancelSwitch,
      discardAndSwitch,
      appliedScopeName,
      complianceTypes,
      policiesReloadCount,
      reloadPolicies,
    };
  },
});
</script>
