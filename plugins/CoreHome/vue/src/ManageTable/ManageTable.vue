<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <table v-content-table class="manageTable">
    <thead>
      <tr>
        <th
          v-for="column in columns"
          :key="column.key"
          :class="column.thClass"
          :aria-sort="column.sortable ? ariaSortFor(column.key) : undefined"
        >
          <button
            v-if="column.sortable"
            type="button"
            class="manageTable__sortButton"
            @click="sortBy(column.key)"
          >{{ labelStart(column.label) }}<span class="manageTable__sortLabelEnd">{{
            labelEnd(column.label)
          }}&nbsp;<span
            class="manageTable__sortIcon"
            :class="sortIconClass(column.key)"
            aria-hidden="true"
          /></span></button>
          <template v-else>{{ column.label }}</template>
        </th>
      </tr>
    </thead>
    <tbody>
      <tr v-show="isLoadingRows">
        <td :colspan="columns.length">
          <ActivityIndicator :loading="isLoadingRows" />
        </td>
      </tr>
      <tr v-show="!isLoadingRows && rows.length === 0">
        <td :colspan="columns.length">{{ emptyText }}</td>
      </tr>
      <tr
        v-for="row in visibleRows"
        :key="`${row[rowKey]}`"
        :id="rowId ? rowId(row) : undefined"
        :class="rowClass"
      >
        <td
          v-for="column in columns"
          :key="column.key"
          :class="column.tdClass || column.thClass"
        >
          <slot
            :name="`cell-${column.key}`"
            :row="row"
          >{{ row[column.key] }}</slot>
        </td>
      </tr>
    </tbody>
  </table>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import ActivityIndicator from '../ActivityIndicator/ActivityIndicator.vue';
import ContentTable from '../ContentTable/ContentTable';
import useSortableTable, { SortableColumn } from './useSortableTable';
import { SortState } from './sortRows';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Row = Record<string, any>;

export interface ManageTableColumn<T = Row> extends SortableColumn<T> {
  label: string;
  sortable?: boolean;
  thClass?: string;
  tdClass?: string;
}

export default defineComponent({
  props: {
    rows: {
      type: Array as PropType<readonly Row[]>,
      required: true,
    },
    columns: {
      type: Array as PropType<readonly ManageTableColumn[]>,
      required: true,
    },
    rowKey: {
      type: String,
      required: true,
    },
    defaultSort: {
      type: Object as PropType<SortState>,
      required: true,
    },
    hashParam: {
      type: String,
      required: true,
    },
    persistKey: String,
    loading: Boolean,
    emptyText: {
      type: String,
      default: '',
    },
    rowId: Function as PropType<(row: Row) => string>,
    rowClass: String,
  },
  components: {
    ActivityIndicator,
  },
  directives: {
    ContentTable,
  },
  setup(props) {
    const {
      sortState,
      sortedRows,
      sortBy,
      ariaSortFor,
      ready,
    } = useSortableTable<Row>(() => props.rows, {
      columns: () => props.columns.filter((column) => column.sortable),
      defaultSort: props.defaultSort,
      hashParam: props.hashParam,
      persistKey: props.persistKey,
    });

    return {
      sortState,
      sortedRows,
      sortBy,
      ariaSortFor,
      ready,
    };
  },
  computed: {
    isLoadingRows(): boolean {
      return this.loading || !this.ready;
    },
    visibleRows(): Row[] {
      return this.ready ? this.sortedRows : [];
    },
  },
  methods: {
    labelStart(label: string): string {
      return label.slice(0, label.lastIndexOf(' ') + 1);
    },
    labelEnd(label: string): string {
      return label.slice(label.lastIndexOf(' ') + 1);
    },
    sortIconClass(column: string): string {
      return this.sortState.column === column ? `manageTable__sortIcon--${this.sortState.order}` : '';
    },
  },
});
</script>
