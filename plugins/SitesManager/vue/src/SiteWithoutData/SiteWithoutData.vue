<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div>
    <a id="start-tracking-back"
       v-if="showMethodDetails"
       @click.prevent="showOverview();"
    >
      <span class="icon-chevron-left"></span>
      {{ translate('Mobile_NavigationBack') }}
    </a>

    <h1 id="start-tracking-data-header">
      {{ headline }}
    </h1>

    <!-- mount once the content is known: vue-entry components only start on mount -->
    <VueEntryContainer v-if="ctaHtml" id="start-tracking-cta" :html="ctaHtml" />

    <ActivityIndicator
      :loading-message="`${translate('SitesManager_DetectingYourSite')}&hellip;`"
      :loading="loading"
    />

    <template v-if="!loading && !showMethodDetails">
      <div class="row" id="start-tracking-detection-failed" v-if="detectionFailed">
        <span class="icon-warning" />
        <h2>{{ translate('SitesManager_SiteWithoutDataDetectionFailedTitle') }}</h2>
        <p v-if="methodsUnavailable">{{ translate('General_ErrorRequest', '', '') }}</p>
        <p v-else>{{ translate('SitesManager_SiteWithoutDataDetectionFailedText') }}</p>
        <button
          type="button"
          class="btn"
          id="start-tracking-detection-retry"
          @click="loadTrackingMethods()"
        >
          {{ translate('SitesManager_SiteWithoutDataDetectionRetry') }}
        </button>
        <a
          v-if="canEditSite"
          :href="$sanitizeUrl(editSiteLink)"
          id="start-tracking-detection-edit-url"
        >
          {{ translate('SitesManager_SiteWithoutDataDetectionFailedEditUrl') }}
        </a>
      </div>

      <div class="row" id="start-tracking-detection" v-if="recommendedMethod">
        <!--div id="share-button">
            <a href="">
                <span class="icon-upload"></span>
                {{ translate('General_Share') }}
            </a>
        </div-->
        <img :src="recommendedMethod.icon" :alt="`${recommendedMethod.name} logo`" />
        <h2>{{ recommendedMethod.recommendationTitle }}</h2>
        <p>
          {{ recommendedMethod.recommendationText }}
        </p>
        <a :href="`#${recommendedMethod.id.toLowerCase()}`"
           class="btn" id="showMethod"
           @click.prevent="showMethod(recommendedMethod.id)">
          {{ recommendedMethod.recommendationButton }}
        </a>
      </div>

      <div class="row" id="start-tracking-method-list" v-if="!methodsUnavailable">
        <span class="icon-search"></span>
        <h2>{{ translate('SitesManager_SiteWithoutDataOtherInstallMethods') }}</h2>
        <p>{{ translate('SitesManager_SiteWithoutDataOtherInstallMethodsIntro') }}</p>
        <ul>
          <li class="list-entry" v-for="method in trackingMethods" :key="method.id">
            <a :href="`#${method.id.toLowerCase()}`" @click.prevent="showMethod(method.id)">
              <img :src="method.icon" class="list-entry-icon" v-if="method.icon" />
              <span class="list-entry-text">{{ method.name }}</span>
            </a>
          </li>
        </ul>
      </div>

      <div id="start-tracking-skip">
        <h2>{{ translate('SitesManager_SiteWithoutDataNotYetReady') }}</h2>
        <div>{{ translate('SitesManager_SiteWithoutDataTemporarilyHidePage') }}</div>
        <a
          :href="ignoreSitesWithoutDataLink"
          class="ignoreSitesWithoutData"
          @click="onIgnoreClick"
        >
          {{ translate('SitesManager_SiteWithoutDataHidePageForHour') }}
        </a>
      </div>

      <VueEntryContainer
        id="start-tracking-after-methods"
        :html="afterTrackingMethodsContent || fetchedAfterTrackingMethodsContent"
      />
    </template>

    <div id="start-tracking-details" :data-method="showMethodDetails.id" v-if="showMethodDetails">
      <!--div id="share-button">
          <a href="">
              <span class="icon-upload"></span>
              {{ translate('General_Share') }}
          </a>
      </div-->
      <img :src="showMethodDetails.icon" :alt="`${showMethodDetails.name} logo`" />
      <VueEntryContainer :html="showMethodDetails.content" />
    </div>

  </div>
</template>

<script lang="ts">
import { defineComponent, watch } from 'vue';
import {
  translate,
  ActivityIndicator,
  AjaxHelper,
  Matomo,
  MatomoUrl,
  VueEntryContainer,
} from 'CoreHome';

interface TrackingMethod {
  id: string,
  name: string,
  type: number,
  content: string,
  recommendationText: string,
  recommendationTitle: string,
  recommendationButton: string,
  icon: string,
  priority: number,
  wasDetected: boolean
}
interface TrackingMethodsResponse {
  trackingMethods: Array<TrackingMethod>,
  recommendedMethod: TrackingMethod|null,
  detectionFailed?: boolean,
  canEditSite?: boolean,
  ctaContent?: string,
  afterTrackingMethodsContent?: string,
}
interface SiteWithoutDataState {
  loading: boolean,
  detectionFailed: boolean,
  methodsUnavailable: boolean,
  canEditSite: boolean,
  abortController: AbortController|null,
  siteDataCheckTimer: number,
  isUnmounted: boolean,
  updateCheckInterval: number,
  currentInterval: number,
  maxInterval: number,
  showMethodDetails: TrackingMethod|null;
  recommendedMethod: TrackingMethod|null,
  trackingMethods: Array<TrackingMethod>,
  fetchedCtaContent: string,
  fetchedAfterTrackingMethodsContent: string,
}

// Detection fetches the site on the server, and on Cloud also looks it up via BuiltWith,
// which can take a while.
// Past this, give up and offer the tracking methods without a detected recommendation.
const DETECTION_TIMEOUT_MS = 30000;

// AjaxHelper never settles an aborted or dropped request, so the timer guarantees an outcome.
// Aborting from outside (a retry, leaving the page) only stops the timer: the request then stays
// unsettled, like any aborted AjaxHelper request.
function fetchWithTimeout<T>(
  params: QueryParameters,
  abortController: AbortController,
  timeoutMs: number,
): Promise<T> {
  let timer = 0;
  const timedOut = new Promise<never>((resolve, reject) => {
    timer = window.setTimeout(() => {
      abortController.abort();
      reject(new Error('The request timed out'));
    }, timeoutMs);
  });
  abortController.signal.addEventListener('abort', () => window.clearTimeout(timer));

  const request = AjaxHelper.fetch<T>(params, { createErrorNotification: false, abortController });

  return Promise.race([request, timedOut]).finally(() => window.clearTimeout(timer));
}

export default defineComponent({
  emits: ['dismissed'],
  props: {
    ctaContent: String,
    afterTrackingMethodsContent: String,
    // Set by the reporting SPA gate; makes dismissal an in-place Ajax hide, not a link navigation.
    embeddedInReporting: Boolean,
  },
  components: {
    ActivityIndicator,
    VueEntryContainer,
  },
  data(): SiteWithoutDataState {
    return {
      loading: true,
      detectionFailed: false,
      methodsUnavailable: false,
      canEditSite: false,
      abortController: null,
      siteDataCheckTimer: 0,
      isUnmounted: false,
      updateCheckInterval: 1000,
      currentInterval: 1000,
      maxInterval: 30000,
      showMethodDetails: null,
      recommendedMethod: null,
      trackingMethods: [],
      fetchedCtaContent: '',
      fetchedAfterTrackingMethodsContent: '',
    };
  },
  created() {
    watch(() => MatomoUrl.hashParsed.value.activeTab as string, (activeTab) => {
      this.showMethodDetails = this.findTrackingMethod(activeTab);
    });

    this.loadTrackingMethods();
    this.checkIfSiteHasData();
  },
  beforeUnmount() {
    this.cancelPendingRequest();

    // the screen can be left without a page load (e.g. to AI Insights): stop polling for tracked
    // data, or a later hit would reload whatever page the user moved on to
    this.isUnmounted = true;
    window.clearTimeout(this.siteDataCheckTimer);
  },
  methods: {
    async loadTrackingMethods(): Promise<void> {
      this.loading = true;

      try {
        let response: TrackingMethodsResponse;

        try {
          response = await this.requestTrackingMethods(false);
        } catch (e) {
          // detection failed or timed out: still offer the methods, without a recommendation
          response = { ...await this.requestTrackingMethods(true), detectionFailed: true };
        }

        this.trackingMethods = response.trackingMethods;
        this.recommendedMethod = response.recommendedMethod;
        this.detectionFailed = !!response.detectionFailed;
        this.canEditSite = !!response.canEditSite;
        this.methodsUnavailable = false;
        this.fetchedCtaContent = response.ctaContent || '';
        this.fetchedAfterTrackingMethodsContent = response.afterTrackingMethodsContent || '';
      } catch (e) {
        // not even the methods could be loaded
        this.trackingMethods = [];
        this.recommendedMethod = null;
        this.detectionFailed = true;
        this.methodsUnavailable = true;
        this.canEditSite = false;
      }

      this.loading = false;
      this.showMethodDetails = this.findTrackingMethod(
        MatomoUrl.hashParsed.value.activeTab as string,
      );
    },
    requestTrackingMethods(skipDetection: boolean): Promise<TrackingMethodsResponse> {
      const params: QueryParameters = {
        module: 'SitesManager',
        action: 'getTrackingMethodsForSite',
      };

      if (skipDetection) {
        params.skipDetection = 1;
      }

      this.cancelPendingRequest();
      const abortController = new AbortController();
      this.abortController = abortController;

      return fetchWithTimeout<TrackingMethodsResponse>(
        params,
        abortController,
        DETECTION_TIMEOUT_MS,
      );
    },
    cancelPendingRequest() {
      if (this.abortController) {
        this.abortController.abort();
        this.abortController = null;
      }
    },
    onIgnoreClick(event: MouseEvent) {
      // standalone page: let the link navigate (controller redirects). SPA: hide in place via Ajax.
      if (!this.embeddedInReporting) {
        return;
      }

      event.preventDefault();

      AjaxHelper.fetch(
        { module: 'SitesManager', action: 'dismissNoDataMessage' },
        { createErrorNotification: false },
      ).then(() => {
        this.$emit('dismissed');
      }).catch(() => {
        // if the Ajax call fails, fall back to the link's normal behaviour
        window.location.href = this.ignoreSitesWithoutDataLink;
      });
    },
    findTrackingMethod(methodId: string|null) {
      if (
        this.recommendedMethod
        && methodId
        && this.recommendedMethod.id.toLowerCase() === methodId.toLowerCase()
      ) {
        return this.recommendedMethod;
      }

      let trackingMethod = null;

      Object.entries(this.trackingMethods).forEach(([, method]) => {
        if (methodId && method.id.toLowerCase() === methodId.toLowerCase()) {
          trackingMethod = method;
        }
      });

      return trackingMethod;
    },
    showMethod(methodId: string) {
      MatomoUrl.updateHash({ ...MatomoUrl.hashParsed.value, activeTab: methodId.toLowerCase() });
    },
    showOverview() {
      MatomoUrl.updateHash({ ...MatomoUrl.hashParsed.value, activeTab: null });
    },
    checkIfSiteHasData() {
      const params: QueryParameters = {
        method: 'Live.getMostRecentVisitsDateTime',
        date: 'today',
        period: 'day',
        idSite: Matomo.idSite,
      };

      const options = {
        // don't show error messages returned from API as notification
        createErrorNotification: false,
      };

      AjaxHelper.fetch(params, options).then((response) => {
        if (this.isUnmounted) {
          return;
        }

        if (response && response.value !== '') {
          window.broadcast.propagateNewPage('date=today');
          return;
        }

        this.siteDataCheckTimer = window.setTimeout(this.checkIfSiteHasData, this.currentInterval);
        this.currentInterval = Math.min(
          this.currentInterval + this.updateCheckInterval,
          this.maxInterval,
        );
      }).catch(() => {
        // ignore errors to no distract user with an error message
      });
    },
  },
  computed: {
    ctaHtml(): string {
      return this.ctaContent || this.fetchedCtaContent;
    },
    ignoreSitesWithoutDataLink() {
      return `?${MatomoUrl.stringify({
        ...MatomoUrl.urlParsed.value,
        module: 'SitesManager',
        action: 'ignoreNoDataMessage',
      })}`;
    },
    editSiteLink(): string {
      const { period, date } = MatomoUrl.urlParsed.value;
      const idSite = MatomoUrl.urlParsed.value.idSite || Matomo.idSite;
      const query = MatomoUrl.stringify({
        module: 'SitesManager',
        action: 'index',
        idSite,
        period,
        date,
      });

      return `?${query}#/?${MatomoUrl.stringify({ editsiteid: idSite })}`;
    },
    headline() {
      if (this.showMethodDetails && this.showMethodDetails.name) {
        if (this.showMethodDetails.type === 99) {
          return this.showMethodDetails.name;
        }
        return translate('SitesManager_SiteWithoutDataInstallWithX', this.showMethodDetails.name);
      }
      return translate('SitesManager_SiteWithoutDataChooseTrackingMethod');
    },
  },
});
</script>
