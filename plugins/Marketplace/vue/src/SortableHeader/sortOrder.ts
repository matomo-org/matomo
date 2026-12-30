/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

export type SortOrder = 'asc' | 'desc';

/**
 * The order after a click on a sortable header: the active column flips, and a newly chosen
 * column starts at the order that suits its data.
 */
export function nextSortOrder(
  column: string,
  sortColumn: string,
  sortOrder: SortOrder,
  firstOrder: SortOrder,
): SortOrder {
  if (column !== sortColumn) {
    return firstOrder;
  }

  return sortOrder === 'asc' ? 'desc' : 'asc';
}
