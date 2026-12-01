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
      <label
        class="reportPicker__label"
        :for="searchId"
      >{{ translate('Comments_SearchReports') }}</label>
      <input
        :id="searchId"
        ref="search"
        v-model="search"
        type="search"
        class="reportPicker__search browser-default"
        :placeholder="translate('Comments_SearchReportsPlaceholder')"
        autocomplete="off"
      />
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
          class="btn btn-flat reportPicker__cancel"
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
      <div class="reportPicker__row">
        <label :for="`${searchId}-metric`">{{ selected.type === 'kpi'
          ? translate('General_Metric')
          : translate('Comments_SortedBy') }}</label>
        <select
          :id="`${searchId}-metric`"
          v-model="metric"
          class="browser-default reportPicker__metric"
        >
          <option
            v-for="option in selected.metrics"
            :key="option.id"
            :value="option.id"
          >{{ option.name }}</option>
        </select>
      </div>
      <div
        v-if="selected.type === 'table'"
        class="reportPicker__row"
      >
        <label :for="`${searchId}-limit`">{{ translate('Comments_RowsToShow') }}</label>
        <select
          :id="`${searchId}-limit`"
          v-model.number="limit"
          class="browser-default reportPicker__limit"
        >
          <option
            v-for="n in maxLimit"
            :key="n"
            :value="n"
          >{{ n }}</option>
        </select>
      </div>
      <div class="reportPicker__row">
        <label :for="`${searchId}-period`">{{ translate('General_Period') }}</label>
        <select
          :id="`${searchId}-period`"
          v-model="period"
          class="browser-default reportPicker__period"
        >
          <option
            v-for="option in periods"
            :key="option.id"
            :value="option.id"
          >{{ option.name }}</option>
        </select>
      </div>
      <div class="reportPicker__row">
        <label :for="`${searchId}-date`">{{ translate('General_Date') }}</label>
        <input
          :id="`${searchId}-date`"
          v-model="date"
          type="text"
          class="browser-default reportPicker__date"
          :aria-describedby="`${searchId}-dateHelp`"
        />
        <span
          :id="`${searchId}-dateHelp`"
          class="reportPicker__help"
        >{{ period === 'range'
          ? translate('Comments_DateRangeHelp')
          : translate('Comments_DateHelp') }}</span>
      </div>
      <div
        v-if="defaultSegment"
        class="reportPicker__row"
      >
        <label class="reportPicker__checkbox">
          <input
            v-model="useSegment"
            type="checkbox"
            class="browser-default"
          />
          <span>{{ translate('Comments_ApplySegment', defaultSegment) }}</span>
        </label>
      </div>
      <div class="reportPicker__buttons">
        <button
          type="button"
          class="btn reportPicker__attach"
          :disabled="!date.trim()"
          @click="attach"
        >{{ translate('Comments_Attach') }}</button>
        <button
          type="button"
          class="btn btn-flat reportPicker__back"
          @click="back"
        >{{ translate('Comments_ChooseAnotherReport') }}</button>
        <button
          type="button"
          class="btn btn-flat reportPicker__cancel"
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
  MatomoUrl,
  NotificationsStore,
  translate,
} from 'CoreHome';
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
  date: string;
  useSegment: boolean;
  uid: number;
}

/**
 * Picks a report of the website to attach to a comment: a KPI with one metric, or a table of its top rows. The
 * period, date and segment start from the object's context (for an insight: its data range).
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
  },
  data(): PickerState {
    pickerCounter += 1;
    const parsed = MatomoUrl.parsed.value;

    return {
      isLoading: true,
      reports: [],
      search: '',
      selected: null,
      metric: '',
      limit: MAX_TABLE_LIMIT,
      period: this.defaults.period || `${parsed.period || 'day'}`,
      date: this.defaults.date || `${parsed.date || 'yesterday'}`,
      useSegment: true,
      uid: pickerCounter,
    };
  },
  created() {
    fetchEmbeddableReports(this.siteId, this.period, this.date).then((reports) => {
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
      this.$nextTick(() => (this.$refs.search as HTMLElement|undefined)?.focus());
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
    periods(): { id: string, name: string }[] {
      return [
        { id: 'day', name: translate('Intl_PeriodDay') },
        { id: 'week', name: translate('Intl_PeriodWeek') },
        { id: 'month', name: translate('Intl_PeriodMonth') },
        { id: 'year', name: translate('Intl_PeriodYear') },
        { id: 'range', name: translate('General_DateRange') },
      ];
    },
  },
  methods: {
    translate,
    categoryLabel(report: EmbeddableReport): string {
      return [report.category, report.subcategory].filter((part) => !!part).join(' › ');
    },
    choose(report: EmbeddableReport) {
      this.selected = report;
      this.metric = report.metrics.length ? report.metrics[0].id : '';
    },
    back() {
      this.selected = null;
      this.$nextTick(() => (this.$refs.search as HTMLElement|undefined)?.focus());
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
        date: this.date.trim(),
        segment: this.useSegment ? this.defaultSegment : '',
        label: report.type === 'kpi' ? `${report.name}: ${metricName}` : report.name,
      };
      if (report.type === 'table') {
        embed.limit = this.limit;
      }
      this.$emit('attach', embed);
    },
  },
});
</script>
