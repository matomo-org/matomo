<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    class="commentEmbed"
    :class="[`commentEmbed--${type}`, { 'commentEmbed--unavailable': isUnavailable }]"
    :aria-busy="isLoading ? 'true' : 'false'"
  >
    <div
      v-if="isLoading"
      class="commentEmbed__loading"
    >
      <ActivityIndicator :loading="true" />
    </div>
    <p
      v-else-if="isUnavailable"
      class="commentEmbed__unavailable"
    >
      <span
        class="icon-info"
        aria-hidden="true"
      />
      {{ translate('Comments_ReportNotAvailable') }}
    </p>
    <template v-else-if="data">
      <div class="commentEmbed__header">
        <span
          class="commentEmbed__icon"
          :class="type === 'kpi' ? 'icon-chart-line' : 'icon-table'"
          aria-hidden="true"
        />
        <div class="commentEmbed__titles">
          <span class="commentEmbed__report">{{ data.category
            ? `${data.category} › ${data.reportName}`
            : data.reportName }}</span>
          <span class="commentEmbed__period">{{ data.periodLabel }}</span>
        </div>
        <a
          class="commentEmbed__open"
          :href="data.reportUrl"
          target="_blank"
          rel="noopener noreferrer"
          :title="translate('Comments_OpenReport')"
          :aria-label="translate('Comments_OpenReportNamed', data.reportName || '')"
        ><span
          class="icon-newtab"
          aria-hidden="true"
        /></a>
      </div>

      <div
        v-if="data.type === 'kpi'"
        class="commentEmbed__kpi"
      >
        <span class="commentEmbed__metric">{{ data.metricName }}</span>
        <div class="commentEmbed__valueRow">
          <span class="commentEmbed__value">{{ data.value }}</span>
          <span
            v-if="data.change"
            class="commentEmbed__change"
            :class="`commentEmbed__change--${data.changeDirection}`"
            :title="translate('Comments_ChangeVsPreviousPeriod')"
          >
            <span
              v-if="data.changeDirection !== 'flat'"
              :class="data.changeDirection === 'up' ? 'icon-arrow-top' : 'icon-arrow-bottom'"
              aria-hidden="true"
            />
            <span class="commentEmbed__changeText">{{ translate(
              'Comments_ChangeVsPrevious',
              data.change,
            ) }}</span>
          </span>
        </div>
        <Sparkline
          v-if="data.sparkline"
          class="commentEmbed__sparkline"
          :params="data.sparkline"
          :width="150"
          :height="32"
        />
      </div>

      <table
        v-else
        class="commentEmbed__table"
      >
        <caption class="commentEmbed__caption">{{ translate(
          'Comments_TopRows',
          `${data.rows ? data.rows.length : 0}`,
          data.reportName || '',
        ) }}</caption>
        <thead>
          <tr>
            <th scope="col">{{ data.dimensionName }}</th>
            <th
              scope="col"
              class="commentEmbed__number"
            >{{ data.metricName }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(row, index) in data.rows"
            :key="index"
          >
            <td class="commentEmbed__label">{{ row.label }}</td>
            <td class="commentEmbed__number">{{ row.value }}</td>
          </tr>
          <tr v-if="!data.rows || !data.rows.length">
            <td
              colspan="2"
              class="commentEmbed__empty"
            >{{ translate('CoreHome_ThereIsNoDataForThisReport') }}</td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';
import { ActivityIndicator, Sparkline, translate } from 'CoreHome';
import { fetchEmbed } from '../api';
import { EmbedData } from '../types';

export interface EmbedState {
  isLoading: boolean;
  data: EmbedData|null;
  observer: IntersectionObserver|null;
}

/**
 * A report attached to a comment, loaded on its own once it scrolls into view, with live data for the dates frozen
 * when the comment was posted. A report that cannot be shown never breaks the comment.
 */
export default defineComponent({
  props: {
    siteId: {
      type: Number,
      required: true,
    },
    commentId: {
      type: Number,
      required: true,
    },
    index: {
      type: Number,
      required: true,
    },
    type: {
      type: String,
      required: true,
    },
  },
  components: {
    ActivityIndicator,
    Sparkline,
  },
  data(): EmbedState {
    return {
      isLoading: true,
      data: null,
      observer: null,
    };
  },
  mounted() {
    if (typeof IntersectionObserver === 'undefined') {
      this.load();
      return;
    }
    this.observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting)) {
        this.disconnect();
        this.load();
      }
    }, { rootMargin: '200px' });
    this.observer.observe(this.$el as HTMLElement);
  },
  beforeUnmount() {
    this.disconnect();
  },
  computed: {
    isUnavailable(): boolean {
      return !this.isLoading && (!this.data || !this.data.available);
    },
  },
  methods: {
    translate,
    disconnect() {
      if (this.observer) {
        this.observer.disconnect();
        this.observer = null;
      }
    },
    load() {
      this.isLoading = true;
      fetchEmbed(this.siteId, this.commentId, this.index).then((data) => {
        this.data = data;
      }).catch(() => {
        this.data = { available: false };
      }).finally(() => {
        this.isLoading = false;
      });
    },
  },
});
</script>
