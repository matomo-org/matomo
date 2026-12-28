/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import {
  ariaSort,
  nextSortState,
  sortRows,
} from './sortRows';

interface Row {
  id: number;
  value: string | number | null;
}

function ids(rows: Row[]): number[] {
  return rows.map((row) => row.id);
}

describe('CoreHome/ManageTable/sortRows', () => {
  const byValue = (row: Row) => row.value;

  it('sorts numbers as numbers, also when they are strings', () => {
    const rows: Row[] = [
      { id: 1, value: '10' },
      { id: 2, value: 9 },
      { id: 3, value: '100' },
    ];

    expect(ids(sortRows(rows, byValue, 'asc'))).toEqual([2, 1, 3]);
    expect(ids(sortRows(rows, byValue, 'desc'))).toEqual([3, 1, 2]);
  });

  it('sorts text without case and with numbers in natural order', () => {
    const rows: Row[] = [
      { id: 1, value: 'report 10' },
      { id: 2, value: 'Report 2' },
      { id: 3, value: 'apple' },
    ];

    expect(ids(sortRows(rows, byValue, 'asc'))).toEqual([3, 2, 1]);
  });

  it('keeps empty values last in both directions', () => {
    const rows: Row[] = [
      { id: 1, value: null },
      { id: 2, value: 'b' },
      { id: 3, value: '' },
      { id: 4, value: 'a' },
    ];

    expect(ids(sortRows(rows, byValue, 'asc'))).toEqual([4, 2, 1, 3]);
    expect(ids(sortRows(rows, byValue, 'desc'))).toEqual([2, 4, 1, 3]);
  });

  it('keeps the original order of equal values', () => {
    const rows: Row[] = [
      { id: 1, value: 'same' },
      { id: 2, value: 'same' },
      { id: 3, value: 'same' },
    ];

    expect(ids(sortRows(rows, byValue, 'desc'))).toEqual([1, 2, 3]);
  });

  it('does not change the input array', () => {
    const rows: Row[] = [{ id: 1, value: 'b' }, { id: 2, value: 'a' }];
    sortRows(rows, byValue, 'asc');

    expect(ids(rows)).toEqual([1, 2]);
  });

  it('reverses the order on the same column and starts ascending on a new column', () => {
    expect(nextSortState({ column: 'name', order: 'asc' }, 'name')).toEqual({ column: 'name', order: 'desc' });
    expect(nextSortState({ column: 'name', order: 'desc' }, 'name')).toEqual({ column: 'name', order: 'asc' });
    expect(nextSortState({ column: 'name', order: 'desc' }, 'id')).toEqual({ column: 'id', order: 'asc' });
  });

  it('gives the aria-sort value of a column', () => {
    expect(ariaSort({ column: 'name', order: 'asc' }, 'name')).toBe('ascending');
    expect(ariaSort({ column: 'name', order: 'desc' }, 'name')).toBe('descending');
    expect(ariaSort({ column: 'name', order: 'asc' }, 'id')).toBe('none');
  });
});
