<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    ref="root"
    class="periodSelector piwikSelector periodSelector-withPrevNext embedPeriodSelector"
    v-expand-on-click="{ expander: 'title' }"
  >
    <button
      type="button"
      class="move-period move-period-prev"
      :title="translate('General_Previous')"
      :aria-label="translate('General_Previous')"
      @click="move(-1)"
    ><span
      class="icon-chevron-left"
      aria-hidden="true"
    /></button>
    <button
      ref="title"
      type="button"
      class="title"
      :title="translate('General_ChooseDate', label)"
      aria-haspopup="dialog"
    >
      <span
        class="icon icon-calendar"
        aria-hidden="true"
      />
      {{ label }}
    </button>
    <button
      type="button"
      class="move-period move-period-next"
      :title="translate('General_Next')"
      :aria-label="translate('General_Next')"
      @click="move(1)"
    ><span
      class="icon-chevron-right"
      aria-hidden="true"
    /></button>

    <div
      class="dropdown embedPeriodSelector__dropdown"
      :class="period === 'range' ? 'dual-calendar' : 'single-calendar'"
      role="dialog"
      :aria-label="translate('General_ChooseDate', label)"
    >
      <div class="flex">
        <div class="period-type embedPeriodSelector__periods">
          <h6><b>{{ translate('General_ChoosePeriod') }}</b></h6>
          <div
            class="embedPeriodSelector__periodList"
            role="radiogroup"
          >
            <label
              v-for="option in periods"
              :key="option.key"
              class="embedPeriodSelector__period"
              :class="{ 'embedPeriodSelector__period--selected': option.key === period }"
            >
              <input
                type="radio"
                class="embedPeriodSelector__radio"
                :name="`${uid}-period`"
                :value="option.key"
                :checked="option.key === period"
                @change="changePeriod(option.key)"
              />
              <span>{{ option.value }}</span>
            </label>
          </div>
        </div>
        <div class="embedPeriodSelector__calendar">
          <PeriodDatePicker
            v-if="period !== 'range'"
            :period="period"
            :date="startDate"
            @select="selectDate($event.date)"
          />
          <DateRangePicker
            v-else
            :start-date="startDate"
            :end-date="endDate"
            @range-change="selectRange($event.start, $event.end)"
          />
          <!-- (a div: pages style paragraphs in cards with an id selector, which would win
            over the colour) -->
          <div
            v-if="rangeError"
            class="embedPeriodSelector__rangeError"
            role="alert"
          >{{ rangeError }}</div>
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import {
  DateRangePicker,
  ExpandOnClick,
  format,
  parseDate,
  PeriodDatePicker,
  Periods,
  translate,
  ucfirst,
} from 'CoreHome';

let selectorCounter = 0;

export interface PeriodValue {
  period: string;
  date: string;
}

/**
 * Matomo's period selector for a report attached to a comment: the same button, arrows and
 * calendars as the one at the top of every page, but for the attached report only (the page's
 * period and date don't change).
 */
export default defineComponent({
  props: {
    period: {
      type: String,
      required: true,
    },
    // a day for day/week/month/year (any day of it), `start,end` for a range
    date: {
      type: String,
      required: true,
    },
    // the longest range that can be attached, in days (0: no limit)
    maxRangeDays: {
      type: Number,
      default: 0,
    },
    // the periods enabled in Matomo's UI (config `enabled_periods_UI`)
    allowedPeriods: {
      type: Array as PropType<string[]>,
      default: () => ['day', 'week', 'month', 'year', 'range'],
    },
  },
  emits: ['change'],
  components: {
    DateRangePicker,
    PeriodDatePicker,
  },
  directives: {
    ExpandOnClick,
  },
  data() {
    selectorCounter += 1;
    return { uid: `embedPeriodSelector${selectorCounter}`, rangeError: '' };
  },
  computed: {
    range(): Date[] {
      try {
        return Periods.parse(this.period, this.date).getDateRange();
      } catch (e) {
        return Periods.parse('day', 'yesterday').getDateRange();
      }
    },
    startDate(): string {
      return format(this.range[0]);
    },
    endDate(): string {
      return format(this.range[1]);
    },
    label(): string {
      try {
        return Periods.parse(this.period, this.date).getPrettyString();
      } catch (e) {
        return this.date;
      }
    },
    periods(): { key: string, value: string }[] {
      return ['day', 'week', 'month', 'year', 'range'].filter(
        (period) => this.allowedPeriods.indexOf(period) !== -1,
      ).map((period) => ({
        key: period,
        value: ucfirst(Periods.get(period).getDisplayText()),
      }));
    },
  },
  methods: {
    translate,
    emitChange(period: string, start: Date, end: Date) {
      const value: PeriodValue = {
        period,
        date: period === 'range' ? `${format(start)},${format(end)}` : format(start),
      };
      this.$emit('change', value);
    },
    changePeriod(period: string) {
      this.rangeError = '';
      if (period === 'range') {
        // the range starts as the period that was chosen
        this.emitChange('range', this.range[0], this.range[1]);
        return;
      }
      const range = Periods.parse(period, this.startDate).getDateRange();
      this.emitChange(period, range[0], range[1]);
    },
    selectDate(date: Date) {
      const range = Periods.parse(this.period, format(date)).getDateRange();
      this.emitChange(this.period, range[0], range[1]);
      this.close();
    },
    selectRange(start: string|null, end: string|null) {
      if (start && end && parseDate(start) <= parseDate(end)) {
        if (this.exceedsMaxRange(parseDate(start), parseDate(end))) {
          // not applied: the report couldn't be attached
          this.rangeError = translate('Comments_ErrorEmbedRangeTooLong', `${this.maxRangeDays}`);
          return;
        }
        this.rangeError = '';
        this.emitChange('range', parseDate(start), parseDate(end));
      }
    },
    exceedsMaxRange(start: Date, end: Date): boolean {
      if (!this.maxRangeDays) {
        return false;
      }
      const days = Math.round((end.getTime() - start.getTime()) / 86400000) + 1;
      return days > this.maxRangeDays;
    },
    // the previous or next period of the same length, as the arrows of Matomo's period selector
    move(direction: number) {
      const [start, end] = this.range;
      if (this.period === 'range') {
        const days = Math.round((end.getTime() - start.getTime()) / 86400000) + 1;
        const newStart = new Date(start.getTime());
        newStart.setDate(newStart.getDate() + direction * days);
        const newEnd = new Date(end.getTime());
        newEnd.setDate(newEnd.getDate() + direction * days);
        this.emitChange('range', newStart, newEnd);
        return;
      }
      const day = new Date((direction < 0 ? start : end).getTime());
      day.setDate(day.getDate() + direction);
      const range = Periods.parse(this.period, format(day)).getDateRange();
      this.emitChange(this.period, range[0], range[1]);
    },
    close() {
      (this.$refs.root as HTMLElement|undefined)?.classList.remove('expanded');
    },
  },
});
</script>
