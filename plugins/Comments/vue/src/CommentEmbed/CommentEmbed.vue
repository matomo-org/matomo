<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    class="card commentEmbed"
    :class="[`commentEmbed--${type}`, { 'commentEmbed--unavailable': isUnavailable }]"
    :aria-busy="isLoading ? 'true' : 'false'"
  >
    <div
      v-if="isLoading && !data"
      class="card-content commentEmbed__loading"
    >
      <ActivityIndicator :loading="true" />
    </div>
    <p
      v-else-if="isUnavailable"
      class="card-content commentEmbed__unavailable"
    >
      <span
        class="icon-info"
        aria-hidden="true"
      />
      {{ translate('Comments_ReportNotAvailable') }}
    </p>
    <template v-else-if="data">
      <div class="commentEmbed__header">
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
          class="icon-show"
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

      <!-- Matomo's report table, as in a dashboard widget -->
      <div
        v-else
        class="commentEmbed__dataTable"
      >
        <div>
          <table
            cellspacing="0"
            class="dataTable"
          >
            <caption class="commentEmbed__caption">{{ translate(
              'Comments_TopRows',
              `${data.rows ? data.rows.length : 0}`,
              data.reportName || '',
            ) }}</caption>
            <thead>
              <tr>
                <th
                  scope="col"
                  class="first label"
                ><div class="thDIV">{{ data.dimensionName }}</div></th>
                <th
                  scope="col"
                  class="last"
                ><div class="thDIV">{{ data.metricName }}</div></th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, index) in data.rows"
                :key="index"
              >
                <td
                  class="label first"
                  :title="row.label"
                ><span class="label"><span class="value">{{ row.label }}</span></span></td>
                <td class="column"><span class="value">{{ row.value }}</span></td>
              </tr>
              <tr
                v-if="!data.rows || !data.rows.length"
                class="nodata"
              >
                <td colspan="2">{{ translate('CoreHome_ThereIsNoDataForThisReport') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { ActivityIndicator, Sparkline, translate } from 'CoreHome';
import { fetchEmbed, fetchEmbedPreview } from '../api';
import { EmbedData, EmbedInput } from '../types';

export interface EmbedState {
  isLoading: boolean;
  data: EmbedData|null;
  observer: IntersectionObserver|null;
  requestCounter: number;
  previewTimer: ReturnType<typeof setTimeout>|null;
}

const PREVIEW_DELAY_MS = 300;

/**
 * A report attached to a comment, loaded on its own once it scrolls into view, with live data for
 * the dates frozen when the comment was posted. A report that cannot be shown never breaks the
 * comment.
 */
export default defineComponent({
  props: {
    siteId: {
      type: Number,
      required: true,
    },
    // a stored embed: its comment and position
    commentId: {
      type: Number,
      default: 0,
    },
    index: {
      type: Number,
      default: 0,
    },
    // or a report being chosen, shown before it is attached
    preview: {
      type: Object as PropType<EmbedInput|null>,
      default: null,
    },
    type: {
      type: String,
      required: true,
    },
  },
  // a preview tells which input it shows and whether that input can be shown (the picker only
  // attaches what was previewed successfully)
  emits: ['previewed'],
  components: {
    ActivityIndicator,
    Sparkline,
  },
  data(): EmbedState {
    return {
      isLoading: true,
      data: null,
      observer: null,
      requestCounter: 0,
      previewTimer: null,
    };
  },
  watch: {
    preview: {
      deep: true,
      handler() {
        // the picker changed: show the new data once the user stopped changing it
        if (this.previewTimer) {
          clearTimeout(this.previewTimer);
        }
        this.previewTimer = setTimeout(() => this.load(), PREVIEW_DELAY_MS);
      },
    },
  },
  mounted() {
    if (this.preview || typeof IntersectionObserver === 'undefined') {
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
    if (this.previewTimer) {
      clearTimeout(this.previewTimer);
    }
  },
  computed: {
    isUnavailable(): boolean {
      // (a preview keeps showing the previous data while new data loads)
      return this.data ? !this.data.available : !this.isLoading;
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
      this.requestCounter += 1;
      const request = this.requestCounter;
      this.isLoading = true;
      const previewKey = this.preview ? JSON.stringify(this.preview) : '';
      const fetched = this.preview
        ? fetchEmbedPreview(this.siteId, this.preview)
        : fetchEmbed(this.siteId, this.commentId, this.index);
      fetched.then((data) => {
        if (request === this.requestCounter) {
          this.data = data;
          if (previewKey) {
            this.$emit('previewed', { key: previewKey, available: !!data.available });
          }
        }
      }).catch(() => {
        if (request === this.requestCounter) {
          this.data = { available: false };
          if (previewKey) {
            this.$emit('previewed', { key: previewKey, available: false });
          }
        }
      }).finally(() => {
        if (request === this.requestCounter) {
          this.isLoading = false;
        }
      });
    },
  },
});
</script>
