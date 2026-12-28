/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

export type SortOrder = 'asc' | 'desc';

export type SortValue = string | number | null | undefined;

export interface SortState {
  column: string;
  order: SortOrder;
}

export type AriaSort = 'ascending' | 'descending' | 'none';

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

function isEmpty(value: SortValue): boolean {
  return value === null || typeof value === 'undefined' || value === '';
}

function isNumeric(value: SortValue): boolean {
  return typeof value === 'number'
    || (typeof value === 'string' && value.trim() !== '' && !Number.isNaN(Number(value)));
}

export function compareSortValues(lhs: SortValue, rhs: SortValue): number {
  if (isNumeric(lhs) && isNumeric(rhs)) {
    return Number(lhs) - Number(rhs);
  }

  return collator.compare(`${lhs}`, `${rhs}`);
}

export function sortRows<T>(
  rows: readonly T[],
  getValue: (row: T) => SortValue,
  order: SortOrder,
): T[] {
  const direction = order === 'desc' ? -1 : 1;

  return [...rows].sort((lhs, rhs) => {
    const lhsValue = getValue(lhs);
    const rhsValue = getValue(rhs);
    const lhsEmpty = isEmpty(lhsValue);
    const rhsEmpty = isEmpty(rhsValue);

    if (lhsEmpty || rhsEmpty) {
      return Number(lhsEmpty) - Number(rhsEmpty);
    }

    return compareSortValues(lhsValue, rhsValue) * direction;
  });
}

export function nextSortState(current: SortState, column: string): SortState {
  if (current.column === column) {
    return { column, order: current.order === 'asc' ? 'desc' : 'asc' };
  }

  return { column, order: 'asc' };
}

export function ariaSort(state: SortState, column: string): AriaSort {
  if (state.column !== column) {
    return 'none';
  }

  return state.order === 'asc' ? 'ascending' : 'descending';
}
