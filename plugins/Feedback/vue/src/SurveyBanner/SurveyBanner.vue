<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div v-if="!isDismissed" class="bannerHeader surveyBanner">
    <span class="surveyBanner__text">{{ banner.bannerText }}</span>
    <a
      class="btn surveyBanner__cta"
      :href="$sanitizeUrl(banner.surveyUrl)"
      target="_blank"
      rel="noopener noreferrer"
      @click="dismiss"
    >{{ banner.ctaText }}</a>
    <button
      type="button"
      class="close-btn surveyBanner__dismiss"
      :title="translate('Feedback_DismissSurveyInvitation')"
      :aria-label="translate('Feedback_DismissSurveyInvitation')"
      @click="dismiss"
    >
      <i class="icon-close white-text" aria-hidden="true"></i>
    </button>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { AjaxHelper } from 'CoreHome';

interface SurveyBannerData {
  campaignId: string;
  bannerText: string;
  ctaText: string;
  surveyUrl: string;
}

interface SurveyBannerState {
  isDismissed: boolean;
}

export default defineComponent({
  props: {
    banner: {
      type: Object as PropType<SurveyBannerData>,
      required: true,
    },
  },
  data(): SurveyBannerState {
    return {
      isDismissed: false,
    };
  },
  methods: {
    dismiss() {
      if (this.isDismissed) {
        return;
      }

      this.isDismissed = true;
      AjaxHelper.post(
        { method: 'Feedback.dismissSurveyCampaign' },
        { campaignId: this.banner.campaignId },
      );
    },
  },
});
</script>
