/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import {
  computed,
  ComputedRef,
  ref,
  Ref,
} from 'vue';
import MatomoUrl from '../MatomoUrl/MatomoUrl';
import {
  AriaSort,
  SortState,
  SortValue,
  ariaSort,
  nextSortState,
  sortRows,
} from './sortRows';
import { loadSavedSorts, saveSort } from './sortPreference';

export interface SortableColumn<T> {
  /**
   * A key with characters other than A-Z, a-z, 0-9, _ and - can be sorted, but its sort is not saved.
   */
  key: string;
  sortValue?(row: T): SortValue;
}

export interface UseSortableTableOptions<T> {
  columns: () => readonly SortableColumn<T>[];
  defaultSort: SortState;
  hashParam: string;
  persistKey?: string;
}

export interface SortableTable<T> {
  sortState: ComputedRef<SortState>;
  sortedRows: ComputedRef<T[]>;
  sortBy: (column: string) => void;
  ariaSortFor: (column: string) => AriaSort;
  ready: Ref<boolean>;
}

function readSortStateFromHash(hashParam: string): SortState|null {
  const raw = MatomoUrl.hashParsed.value[hashParam];
  if (typeof raw !== 'string') {
    return null;
  }

  const separator = raw.lastIndexOf('.');
  const column = raw.slice(0, Math.max(separator, 0));
  const order = raw.slice(separator + 1);
  if (!column || (order !== 'asc' && order !== 'desc')) {
    return null;
  }

  return { column, order };
}

function writeSortStateToHash(hashParam: string, state: SortState): void {
  MatomoUrl.updateHash({
    ...MatomoUrl.hashParsed.value,
    [hashParam]: `${state.column}.${state.order}`,
  });
}

export default function useSortableTable<T>(
  rows: () => readonly T[],
  options: UseSortableTableOptions<T>,
): SortableTable<T> {
  const columnsByKey = computed(() => new Map(
    options.columns().map((column) => [column.key, column]),
  ));

  const savedSort = ref<SortState|null>(null);
  const ready = ref(!options.persistKey);

  if (options.persistKey) {
    const { persistKey } = options;
    loadSavedSorts().then((sorts) => {
      savedSort.value = sorts[persistKey] || null;
    }).finally(() => {
      ready.value = true;
    });
  }

  const sortState = computed<SortState>(() => {
    const candidates = [readSortStateFromHash(options.hashParam), savedSort.value];
    const known = candidates.find((state) => state && columnsByKey.value.has(state.column));

    return known || options.defaultSort;
  });

  const sortedRows = computed(() => {
    const { column, order } = sortState.value;
    const definition = columnsByKey.value.get(column);
    const getValue = definition?.sortValue
      ? (row: T) => definition.sortValue!(row)
      : (row: T) => (row as unknown as Record<string, SortValue>)[column];

    return sortRows(rows(), getValue, order);
  });

  return {
    sortState,
    sortedRows,
    sortBy(column: string) {
      const next = nextSortState(sortState.value, column);
      writeSortStateToHash(options.hashParam, next);
      if (options.persistKey) {
        saveSort(options.persistKey, next);
      }
    },
    ariaSortFor(column: string) {
      return ariaSort(sortState.value, column);
    },
    ready,
  };
}
