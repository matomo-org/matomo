<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    class="reportPicker"
    role="group"
    :aria-label="translate('Comments_AttachReport')"
    @keydown.esc.stop.prevent="$emit('cancel')"
  >
    <div
      v-if="isLoading"
      class="reportPicker__loading"
    >
      <ActivityIndicator :loading="true" />
    </div>
    <template v-else-if="!selected">
      <div class="reportPicker__search">
        <Field
          v-model="search"
          uicontrol="text"
          :name="`${searchId}-search`"
          :title="translate('Comments_SearchReports')"
          :placeholder="translate('Comments_SearchReportsPlaceholder')"
          :full-width="true"
          :autofocus="true"
          autocomplete="off"
        />
      </div>
      <ul
        class="reportPicker__list"
        :aria-label="translate('General_Reports')"
      >
        <li
          v-for="report in filteredReports"
          :key="report.uniqueId"
          class="reportPicker__item"
        >
          <button
            type="button"
            class="reportPicker__choose"
            @click="choose(report)"
          >
            <span
              :class="report.type === 'kpi' ? 'icon-chart-line' : 'icon-table'"
              aria-hidden="true"
            />
            <span class="reportPicker__reportName">{{ report.name }}</span>
            <span class="reportPicker__category">{{ categoryLabel(report) }}</span>
          </button>
        </li>
        <li
          v-if="!filteredReports.length"
          class="reportPicker__none"
        >{{ translate('Comments_NoReportsFound') }}</li>
      </ul>
      <div class="reportPicker__buttons">
        <button
          type="button"
          class="btn-flat reportPicker__cancel"
          @click="$emit('cancel')"
        >{{ translate('General_Cancel') }}</button>
      </div>
    </template>
    <div
      v-else
      class="reportPicker__config"
    >
      <h4 class="reportPicker__title">
        <span
          :class="selected.type === 'kpi' ? 'icon-chart-line' : 'icon-table'"
          aria-hidden="true"
        />
        {{ selected.name }}
        <span class="reportPicker__typeBadge">{{ selected.type === 'kpi'
          ? translate('Comments_EmbedTypeKpi')
          : translate('General_Table') }}</span>
      </h4>
      <div class="reportPicker__columns">
        <div class="reportPicker__controls">
          <div class="reportPicker__field reportPicker__metric">
            <Field
              v-model="metric"
              uicontrol="select"
              :name="`${searchId}-metric`"
              :title="selected.type === 'kpi'
                ? translate('General_Metric')
                : translate('Comments_SortedBy')"
              :options="metricOptions"
              :full-width="true"
            />
          </div>
          <div
            v-if="selected.type === 'table'"
            class="reportPicker__field reportPicker__limit"
          >
            <Field
              v-model="limit"
              uicontrol="select"
              :name="`${searchId}-limit`"
              :title="translate('Comments_RowsToShow')"
              :options="limitOptions"
              :full-width="true"
            />
          </div>
          <div class="reportPicker__field reportPicker__dates">
            <span class="reportPicker__fieldLabel">{{ translate('General_Date') }}</span>
            <EmbedPeriodSelector
              :period="period"
              :date="dateParameter"
              :allowed-periods="allowedPeriods"
              :max-range-days="maxRangeDays"
              @change="changeDate($event)"
            />
          </div>
          <div
            v-if="defaultSegment"
            class="reportPicker__field reportPicker__segment"
          >
            <Field
              v-model="useSegment"
              uicontrol="checkbox"
              :name="`${searchId}-segment`"
              :title="translate('Comments_ApplySegment', defaultSegment)"
            />
          </div>
        </div>
        <div
          class="reportPicker__preview"
          :aria-label="translate('Comments_Preview')"
          role="region"
        >
          <span class="reportPicker__fieldLabel">{{ translate('Comments_Preview') }}</span>
          <div
            v-if="selectedUnavailable"
            class="reportPicker__unavailable"
          >{{ translate('Comments_ReportNotAvailableForPeriod') }}</div>
          <CommentEmbed
            v-else
            :site-id="siteId"
            :type="selected.type"
            :preview="previewInput"
            @previewed="onPreviewed($event)"
          />
        </div>
      </div>
      <div class="reportPicker__buttons">
        <button
          type="button"
          class="btn reportPicker__attach"
          :disabled="!canAttach"
          @click="attach"
        >{{ translate('Comments_Attach') }}</button>
        <button
          type="button"
          class="btn-flat reportPicker__back"
          @click="back"
        >{{ translate('Comments_ChooseAnotherReport') }}</button>
        <button
          type="button"
          class="btn-flat reportPicker__cancel"
          @click="$emit('cancel')"
        >{{ translate('General_Cancel') }}</button>
      </div>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import {
  ActivityIndicator,
  format,
  MatomoUrl,
  NotificationsStore,
  Periods,
  translate,
} from 'CoreHome';
import { Field } from 'CorePluginsAdmin';
import CommentEmbed from '../CommentEmbed/CommentEmbed.vue';
import EmbedPeriodSelector from '../EmbedPeriodSelector/EmbedPeriodSelector.vue';
import { errorMessage, fetchEmbeddableReports } from '../api';
import {
  EmbeddableReport,
  EmbeddableReports,
  EmbedDefaults,
  EmbedInput,
  PendingEmbed,
} from '../types';

const MAX_TABLE_LIMIT = 10;
const DEFAULT_TABLE_LIMIT = 5;

let pickerCounter = 0;

export interface PickerState {
  isLoading: boolean;
  reports: EmbeddableReport[];
  search: string;
  selected: EmbeddableReport|null;
  metric: string;
  limit: number;
  period: string;
  date: string;
  useSegment: boolean;
  uid: number;
  // the periods enabled in Matomo's UI
  allowedPeriods: string[];
  // the longest date range that can be attached
  maxRangeDays: number;
  // the report list was loaded for another period or date: the selected report may not exist there
  selectedUnavailable: boolean;
  // the input the preview last showed successfully (JSON), Attach is only possible for it
  previewedKey: string;
  catalogRequest: number;
}

/**
 * Picks a report of the website to attach to a comment: a KPI with one metric, or a table of its
 * top rows. The period, date and segment start from the object's context (for an insight: its data
 * range).
 */
export default defineComponent({
  props: {
    siteId: {
      type: Number,
      required: true,
    },
    defaults: {
      type: Object as PropType<EmbedDefaults>,
      default: () => ({}),
    },
  },
  emits: ['attach', 'cancel'],
  components: {
    ActivityIndicator,
    CommentEmbed,
    EmbedPeriodSelector,
    Field,
  },
  data(): PickerState {
    pickerCounter += 1;
    const parsed = MatomoUrl.parsed.value;
    // the object's context (an insight's data range), else the page's period and date
    let period = this.defaults.period || `${parsed.period || 'day'}`;
    let range: Date[];
    try {
      range = Periods.parse(period, this.defaults.date || `${parsed.date || 'yesterday'}`).getDateRange();
    } catch (e) {
      period = 'day';
      range = Periods.parse('day', 'yesterday').getDateRange();
    }

    return {
      isLoading: true,
      reports: [],
      search: '',
      selected: null,
      metric: '',
      limit: DEFAULT_TABLE_LIMIT,
      period,
      date: period === 'range' ? `${format(range[0])},${format(range[1])}` : format(range[0]),
      useSegment: true,
      uid: pickerCounter,
      allowedPeriods: [],
      maxRangeDays: 0,
      selectedUnavailable: false,
      previewedKey: '',
      catalogRequest: 0,
    };
  },
  created() {
    this.loadReports().then((catalog) => {
      if (catalog && catalog.periods.indexOf(this.period) === -1 && catalog.periods.length) {
        // the object's period is disabled in this Matomo: start from an enabled one
        const range = Periods.parse(catalog.periods[0], this.startDate).getDateRange();
        this.changeDate({ period: catalog.periods[0], date: format(range[0]) });
      }
    }).catch((error) => {
      NotificationsStore.show({
        message: errorMessage(error),
        context: 'error',
        type: 'toast',
        id: 'commentsReportPicker',
      });
      this.$emit('cancel');
    }).finally(() => {
      this.isLoading = false;
      this.focusSearch();
    });
  },
  computed: {
    searchId(): string {
      return `commentsReportPicker${this.uid}`;
    },
    maxLimit(): number {
      return MAX_TABLE_LIMIT;
    },
    defaultSegment(): string {
      if (typeof this.defaults.segment === 'string') {
        return this.defaults.segment;
      }
      return `${MatomoUrl.parsed.value.segment || ''}`;
    },
    filteredReports(): EmbeddableReport[] {
      const words = this.search.toLowerCase().split(/\s+/).filter((word) => word !== '');
      if (!words.length) {
        return this.reports;
      }
      return this.reports.filter((report) => {
        const haystack = `${report.name} ${report.category} ${report.subcategory}`.toLowerCase();
        return words.every((word) => haystack.indexOf(word) !== -1);
      });
    },
    dateParameter(): string {
      return this.date;
    },
    startDate(): string {
      return this.date.split(',')[0];
    },
    canAttach(): boolean {
      return !!this.previewInput && !this.selectedUnavailable && !!this.dateParameter
        && this.previewedKey === JSON.stringify(this.previewInput);
    },
    // what would be attached, for the preview
    previewInput(): EmbedInput|null {
      if (!this.selected) {
        return null;
      }
      return this.embedInput(this.selected);
    },
    metricOptions(): { key: string, value: string }[] {
      const metrics = this.selected ? this.selected.metrics : [];
      return metrics.map((metric) => ({ key: metric.id, value: metric.name }));
    },
    limitOptions(): { key: number, value: string }[] {
      const options = [];
      for (let n = 1; n <= MAX_TABLE_LIMIT; n += 1) {
        options.push({ key: n, value: `${n}` });
      }
      return options;
    },
  },
  methods: {
    translate,
    /**
     * The reports (names, metrics, availability) depend on the period and date: loaded again
     * whenever they change. Only the answer to the latest request is used.
     */
    loadReports(): Promise<EmbeddableReports|null> {
      this.catalogRequest += 1;
      const request = this.catalogRequest;
      const { siteId, period, dateParameter } = this;
      return fetchEmbeddableReports(siteId, period, dateParameter).then((catalog) => {
        if (request !== this.catalogRequest) {
          return null;
        }
        this.reports = catalog.reports;
        this.allowedPeriods = catalog.periods;
        this.maxRangeDays = catalog.maxRangeDays || 0;
        if (this.selected) {
          const { uniqueId } = this.selected;
          const current = catalog.reports.find((report) => report.uniqueId === uniqueId);
          this.selectedUnavailable = !current;
          if (current) {
            this.selected = current;
            if (!current.metrics.some((metric) => metric.id === this.metric)) {
              this.metric = current.metrics.length ? current.metrics[0].id : '';
            }
          }
        }
        return catalog;
      });
    },
    changeDate(value: { period: string, date: string }) {
      if (value.period === this.period && value.date === this.date) {
        return;
      }
      this.period = value.period;
      this.date = value.date;
      this.loadReports().catch((error) => {
        NotificationsStore.show({
          message: errorMessage(error),
          context: 'error',
          type: 'toast',
          id: 'commentsReportPicker',
        });
      });
    },
    onPreviewed(result: { key: string, available: boolean }) {
      if (result.available) {
        this.previewedKey = result.key;
      } else if (result.key === this.previewedKey) {
        this.previewedKey = '';
      }
    },
    embedInput(report: EmbeddableReport): EmbedInput {
      const input: EmbedInput = {
        report: report.uniqueId,
        metric: this.metric,
        period: this.period,
        date: this.date,
        segment: this.useSegment ? this.defaultSegment : '',
      };
      if (report.type === 'table') {
        input.limit = parseInt(`${this.limit}`, 10);
      }
      return input;
    },
    focusSearch() {
      this.$nextTick(() => {
        (this.$el as HTMLElement).querySelector<HTMLInputElement>('.reportPicker__search input')?.focus();
      });
    },
    categoryLabel(report: EmbeddableReport): string {
      return [report.category, report.subcategory].filter((part) => !!part).join(' › ');
    },
    choose(report: EmbeddableReport) {
      this.selected = report;
      this.selectedUnavailable = false;
      this.previewedKey = '';
      this.metric = report.metrics.length ? report.metrics[0].id : '';
    },
    back() {
      this.selected = null;
      this.focusSearch();
    },
    attach() {
      if (!this.selected || !this.canAttach) {
        return;
      }
      const report = this.selected;
      const metricName = report.metrics.find((option) => option.id === this.metric)?.name || '';
      const embed: PendingEmbed = {
        ...this.embedInput(report),
        type: report.type,
        label: report.type === 'kpi' ? `${report.name}: ${metricName}` : report.name,
      };
      this.$emit('attach', embed);
    },
  },
});
</script>
