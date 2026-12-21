/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import AjaxHelper from '../AjaxHelper/AjaxHelper';
import Matomo from '../Matomo/Matomo';
import { SortState } from './sortRows';

export const SORT_PREFERENCE_NAME = 'manageTableSort';
export const MAX_SAVED_TABLES = 50;

const TABLE_KEY_PATTERN = /^[A-Za-z0-9.-]{1,64}$/;
const COLUMN_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

export type SavedSorts = Record<string, SortState>;

export function isValidTableKey(tableKey: string): boolean {
  return TABLE_KEY_PATTERN.test(tableKey);
}

export function parseSavedSorts(value: unknown): SavedSorts {
  const result: SavedSorts = {};
  if (typeof value !== 'string' || !value) {
    return result;
  }

  value.split(';').slice(0, MAX_SAVED_TABLES).forEach((entry) => {
    const [tableKey, sort] = entry.split('=');
    const [column, order] = (sort || '').split('.');
    if (
      isValidTableKey(tableKey || '')
      && COLUMN_PATTERN.test(column || '')
      && (order === 'asc' || order === 'desc')
    ) {
      result[tableKey] = { column, order };
    }
  });

  return result;
}

export function serializeSavedSorts(sorts: SavedSorts): string {
  return Object.keys(sorts)
    .filter((tableKey) => isValidTableKey(tableKey) && COLUMN_PATTERN.test(sorts[tableKey].column))
    .slice(-MAX_SAVED_TABLES)
    .map((tableKey) => `${tableKey}=${sorts[tableKey].column}.${sorts[tableKey].order}`)
    .join(';');
}

function canSave(): boolean {
  return !!Matomo.userLogin && Matomo.userLogin !== 'anonymous';
}

let savedSortsPromise: Promise<SavedSorts>|null = null;
let saveQueue: Promise<void> = Promise.resolve();

function fetchSavedSorts(): Promise<SavedSorts> {
  return AjaxHelper.fetch<{ value?: unknown }>(
    {
      method: 'UsersManager.getUserPreference',
      preferenceName: SORT_PREFERENCE_NAME,
    },
    { createErrorNotification: false, abortable: false },
  ).then((response) => parseSavedSorts(response?.value));
}

export function loadSavedSorts(): Promise<SavedSorts> {
  if (!canSave()) {
    return Promise.resolve({});
  }

  if (!savedSortsPromise) {
    savedSortsPromise = fetchSavedSorts().catch(() => ({}));
  }

  return savedSortsPromise;
}

export function saveSort(tableKey: string, state: SortState): Promise<void> {
  if (!canSave() || !isValidTableKey(tableKey) || !COLUMN_PATTERN.test(state.column)) {
    return Promise.resolve();
  }

  saveQueue = saveQueue.then(() => fetchSavedSorts()).then((sorts) => {
    const updated: SavedSorts = { ...sorts };
    delete updated[tableKey];
    updated[tableKey] = state;

    return AjaxHelper.post(
      { method: 'UsersManager.setUserPreference' },
      {
        userLogin: Matomo.userLogin,
        preferenceName: SORT_PREFERENCE_NAME,
        preferenceValue: serializeSavedSorts(updated),
      },
      { createErrorNotification: false, abortable: false },
    ).then(() => {
      savedSortsPromise = Promise.resolve(updated);
    });
  }).catch(() => undefined);

  return saveQueue;
}
