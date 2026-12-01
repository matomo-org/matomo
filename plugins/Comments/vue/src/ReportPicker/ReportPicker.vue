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
        :aria-label="translate('Comments_Reports')"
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
          : translate('Comments_EmbedTypeTable') }}</span>
      </h4>
      <div class="reportPicker__fields">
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
        <div class="reportPicker__field reportPicker__period">
          <Field
            :model-value="period"
            uicontrol="select"
            :name="`${searchId}-period`"
            :title="translate('General_Period')"
            :options="periods"
            :full-width="true"
            @update:model-value="changePeriod($event)"
          />
        </div>
      </div>
      <div class="reportPicker__dates">
        <h6 class="reportPicker__datesTitle">
          {{ translate('General_Date') }}: <span class="reportPicker__dateLabel">{{ dateLabel }}</span>
        </h6>
        <PeriodDatePicker
          v-if="period !== 'range'"
          class="reportPicker__calendar"
          :period="period"
          :date="startDate"
          @select="selectDate($event.date)"
        />
        <DateRangePicker
          v-else
          class="reportPicker__calendar"
          :start-date="startDate"
          :end-date="endDate"
          @range-change="selectRange($event.start, $event.end)"
        />
      </div>
      <div class="reportPicker__fields">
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
      <div class="reportPicker__buttons">
        <button
          type="button"
          class="btn reportPicker__attach"
          :disabled="!startDate"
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
  DateRangePicker,
  format,
  MatomoUrl,
  NotificationsStore,
  parseDate,
  PeriodDatePicker,
  Periods,
  translate,
  ucfirst,
} from 'CoreHome';
import { Field } from 'CorePluginsAdmin';
import { errorMessage, fetchEmbeddableReports } from '../api';
import { EmbeddableReport, EmbedDefaults, PendingEmbed } from '../types';

const MAX_TABLE_LIMIT = 5;

let pickerCounter = 0;

export interface PickerState {
  isLoading: boolean;
  reports: EmbeddableReport[];
  search: string;
  selected: EmbeddableReport|null;
  metric: string;
  limit: number;
  period: string;
  startDate: string;
  endDate: string;
  useSegment: boolean;
  uid: number;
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
    DateRangePicker,
    Field,
    PeriodDatePicker,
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
      limit: MAX_TABLE_LIMIT,
      period,
      startDate: format(range[0]),
      endDate: format(range[1]),
      useSegment: true,
      uid: pickerCounter,
    };
  },
  created() {
    fetchEmbeddableReports(this.siteId, this.period, this.dateParameter).then((reports) => {
      this.reports = reports;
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
      return this.period === 'range' ? `${this.startDate},${this.endDate}` : this.startDate;
    },
    dateLabel(): string {
      try {
        return Periods.parse(this.period, this.dateParameter).getPrettyString();
      } catch (e) {
        return this.dateParameter;
      }
    },
    periods(): { key: string, value: string }[] {
      // as Matomo's period selector names them
      return ['day', 'week', 'month', 'year', 'range'].map((period) => ({
        key: period,
        value: ucfirst(Periods.get(period).getDisplayText()),
      }));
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
    changePeriod(period: string) {
      if (period === 'range') {
        // the range starts as the period that was chosen
        const range = Periods.parse(this.period, this.startDate).getDateRange();
        this.startDate = format(range[0]);
        this.endDate = format(range[1]);
      } else {
        const range = Periods.parse(period, this.startDate).getDateRange();
        this.startDate = format(range[0]);
        this.endDate = format(range[1]);
      }
      this.period = period;
    },
    selectDate(date: Date) {
      const range = Periods.parse(this.period, format(date)).getDateRange();
      this.startDate = format(range[0]);
      this.endDate = format(range[1]);
    },
    selectRange(start: string|null, end: string|null) {
      if (start && end && parseDate(start) <= parseDate(end)) {
        this.startDate = start;
        this.endDate = end;
      }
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
      this.metric = report.metrics.length ? report.metrics[0].id : '';
    },
    back() {
      this.selected = null;
      this.focusSearch();
    },
    attach() {
      if (!this.selected) {
        return;
      }
      const report = this.selected;
      const metricName = report.metrics.find((option) => option.id === this.metric)?.name || '';
      const embed: PendingEmbed = {
        report: report.uniqueId,
        type: report.type,
        metric: this.metric,
        period: this.period,
        date: this.dateParameter,
        segment: this.useSegment ? this.defaultSegment : '',
        label: report.type === 'kpi' ? `${report.name}: ${metricName}` : report.name,
      };
      if (report.type === 'table') {
        embed.limit = parseInt(`${this.limit}`, 10);
      }
      this.$emit('attach', embed);
    },
  },
});
</script>
