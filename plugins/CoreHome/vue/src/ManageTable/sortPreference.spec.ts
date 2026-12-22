/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

const mocks = vi.hoisted(() => ({
  matomo: { userLogin: 'someuser' as string | undefined },
  fetch: vi.fn(),
  post: vi.fn(),
}));

vi.mock('../Matomo/Matomo', () => ({ default: mocks.matomo }));

vi.mock('../AjaxHelper/AjaxHelper', () => ({
  default: { fetch: mocks.fetch, post: mocks.post },
}));

type SortPreferenceModule = typeof import('./sortPreference');

async function importFresh(): Promise<SortPreferenceModule> {
  vi.resetModules();
  return import('./sortPreference');
}

describe('CoreHome/ManageTable/sortPreference', () => {
  beforeEach(() => {
    mocks.matomo.userLogin = 'someuser';
    mocks.fetch.mockReset();
    mocks.post.mockReset();
    mocks.post.mockResolvedValue({ result: 'success' });
  });

  it('reads back what it writes', async () => {
    const { parseSavedSorts, serializeSavedSorts } = await importFresh();
    const sorts = {
      'CustomReports.manage': { column: 'name', order: 'desc' as const },
      'Funnels.manage': { column: 'created_date', order: 'asc' as const },
    };

    expect(serializeSavedSorts(sorts)).toBe('CustomReports.manage=name.desc;Funnels.manage=created_date.asc');
    expect(parseSavedSorts(serializeSavedSorts(sorts))).toEqual(sorts);
  });

  it('returns no entries for an empty or non-string value', async () => {
    const { parseSavedSorts } = await importFresh();

    expect(parseSavedSorts('')).toEqual({});
    expect(parseSavedSorts(false)).toEqual({});
    expect(parseSavedSorts(null)).toEqual({});
    expect(parseSavedSorts(42)).toEqual({});
  });

  it('ignores malformed entries and keeps valid ones', async () => {
    const { parseSavedSorts } = await importFresh();

    expect(parseSavedSorts('a.b=name.up;=name.asc;x=.asc;x y=name.asc;ok=name.asc;bad=na:me.desc'))
      .toEqual({ ok: { column: 'name', order: 'asc' } });
  });

  it('keeps at most the maximum number of tables, dropping the oldest', async () => {
    const { MAX_SAVED_TABLES, parseSavedSorts, serializeSavedSorts } = await importFresh();
    const sorts: Record<string, { column: string, order: 'asc' }> = {};
    for (let i = 0; i < MAX_SAVED_TABLES + 10; i += 1) {
      sorts[`t${i}`] = { column: 'name', order: 'asc' };
    }

    const parsed = parseSavedSorts(serializeSavedSorts(sorts));

    expect(Object.keys(parsed)).toHaveLength(MAX_SAVED_TABLES);
    expect(parsed[`t${MAX_SAVED_TABLES + 9}`]).toBeDefined();
    expect(parsed.t0).toBeUndefined();
  });

  it('loads the saved sorts once for each page', async () => {
    const { loadSavedSorts } = await importFresh();
    mocks.fetch.mockResolvedValue({ value: 'CustomReports.manage=name.desc' });

    const first = await loadSavedSorts();
    const second = await loadSavedSorts();

    expect(first).toEqual({ 'CustomReports.manage': { column: 'name', order: 'desc' } });
    expect(second).toEqual(first);
    expect(mocks.fetch).toHaveBeenCalledTimes(1);
    expect(mocks.fetch.mock.calls[0][0]).toEqual({
      method: 'UsersManager.getUserPreference',
      preferenceName: 'manageTableSort',
    });
    expect(mocks.fetch.mock.calls[0][1])
      .toEqual({ createErrorNotification: false, abortable: false });
  });

  it('gives no saved sorts when the request fails', async () => {
    const { loadSavedSorts } = await importFresh();
    mocks.fetch.mockRejectedValue(new Error('failed'));

    await expect(loadSavedSorts()).resolves.toEqual({});
  });

  it('saves the sort of a table and keeps the sorts of other tables', async () => {
    const { loadSavedSorts, saveSort } = await importFresh();
    mocks.fetch.mockResolvedValue({ value: 'CustomReports.manage=name.desc;Funnels.manage=idfunnel.asc' });

    await saveSort('CustomReports.manage', { column: 'idcustomreport', order: 'asc' });
    const saved = await loadSavedSorts();

    expect(mocks.post).toHaveBeenCalledWith(
      { method: 'UsersManager.setUserPreference' },
      {
        userLogin: 'someuser',
        preferenceName: 'manageTableSort',
        preferenceValue: 'Funnels.manage=idfunnel.asc;CustomReports.manage=idcustomreport.asc',
      },
      { createErrorNotification: false, abortable: false },
    );
    expect(saved['CustomReports.manage']).toEqual({ column: 'idcustomreport', order: 'asc' });
  });

  it('merges a save into the stored value, not the value loaded with the page', async () => {
    const { loadSavedSorts, saveSort } = await importFresh();
    mocks.fetch.mockResolvedValueOnce({ value: 'CustomReports.manage=name.desc' });
    await loadSavedSorts();
    mocks.fetch.mockResolvedValueOnce({ value: 'CustomReports.manage=name.desc;Funnels.manage=idfunnel.asc' });

    await saveSort('CustomReports.manage', { column: 'name', order: 'asc' });

    expect(mocks.post.mock.calls[0][1].preferenceValue)
      .toBe('Funnels.manage=idfunnel.asc;CustomReports.manage=name.asc');
  });

  it('does not save when the stored value cannot be read', async () => {
    const { saveSort } = await importFresh();
    mocks.fetch.mockRejectedValue(new Error('failed'));

    await saveSort('CustomReports.manage', { column: 'name', order: 'asc' });
    await new Promise((resolve) => { setTimeout(resolve, 0); });

    expect(mocks.post).not.toHaveBeenCalled();
  });

  it('sends each save after the previous one has finished', async () => {
    const { saveSort } = await importFresh();
    let stored = '';
    mocks.fetch.mockImplementation(() => Promise.resolve({ value: stored }));
    let finishFirstPost: () => void = () => undefined;
    mocks.post.mockImplementationOnce((_query, { preferenceValue }) => new Promise<void>((resolve) => {
      finishFirstPost = () => {
        stored = preferenceValue;
        resolve();
      };
    }));
    mocks.post.mockImplementationOnce((_query, { preferenceValue }) => {
      stored = preferenceValue;
      return Promise.resolve();
    });

    saveSort('CustomReports.manage', { column: 'name', order: 'asc' });
    const second = saveSort('CustomReports.manage', { column: 'name', order: 'desc' });
    await new Promise((resolve) => { setTimeout(resolve, 0); });

    expect(mocks.post).toHaveBeenCalledTimes(1);

    finishFirstPost();
    await second;

    expect(mocks.post).toHaveBeenCalledTimes(2);
    expect(stored).toBe('CustomReports.manage=name.desc');
  });

  it('does not load or save for the anonymous user', async () => {
    const { loadSavedSorts, saveSort } = await importFresh();
    mocks.matomo.userLogin = 'anonymous';

    saveSort('CustomReports.manage', { column: 'name', order: 'asc' });

    await expect(loadSavedSorts()).resolves.toEqual({});
    expect(mocks.fetch).not.toHaveBeenCalled();
    expect(mocks.post).not.toHaveBeenCalled();
  });

  it('does not save a sort for an invalid table key', async () => {
    const { loadSavedSorts, saveSort } = await importFresh();
    mocks.fetch.mockResolvedValue({ value: false });

    await saveSort('Custom Reports', { column: 'name', order: 'asc' });
    await loadSavedSorts();

    expect(mocks.post).not.toHaveBeenCalled();
  });

  it('does not save a sort for a column key that cannot be stored', async () => {
    const { saveSort } = await importFresh();
    mocks.fetch.mockResolvedValue({ value: 'CustomReports.manage=name.desc' });

    await saveSort('CustomReports.manage', { column: 'meta.name', order: 'asc' });

    expect(mocks.fetch).not.toHaveBeenCalled();
    expect(mocks.post).not.toHaveBeenCalled();
  });
});
