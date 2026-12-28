/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';
import type { Ref } from 'vue';

const mocks = vi.hoisted(() => ({
  fetch: vi.fn(),
  post: vi.fn(),
  updateHash: vi.fn(),
}));

vi.mock('../Matomo/Matomo', () => ({ default: { userLogin: 'someuser' } }));

vi.mock('../AjaxHelper/AjaxHelper', () => ({
  default: { fetch: mocks.fetch, post: mocks.post },
}));

vi.mock('../MatomoUrl/MatomoUrl', async () => {
  const { ref } = await vi.importActual<typeof import('vue')>('vue');
  const hashParsed = ref<Record<string, unknown>>({});
  mocks.updateHash.mockImplementation((params: Record<string, unknown>) => {
    hashParsed.value = { ...params };
  });

  return { default: { hashParsed, updateHash: mocks.updateHash } };
});

vi.mock('../ContentTable/ContentTable', () => ({ default: {} }));

vi.mock('../translate', () => ({
  translate: (key: string) => key,
}));

interface Report {
  id: number;
  name: string;
  owner: string | null;
}

const reports: Report[] = [
  { id: 1, name: 'Beta', owner: 'zoe' },
  { id: 2, name: 'alpha', owner: null },
  { id: 3, name: 'Gamma', owner: 'adam' },
];

const columns = [
  { key: 'id', label: 'Id', sortable: true, thClass: 'index' },
  { key: 'name', label: 'Name', sortable: true, thClass: 'name' },
  {
    key: 'owner',
    label: 'Owner',
    sortable: true,
    thClass: 'owner',
    sortValue: (row: Report) => row.owner,
  },
  { key: 'actions', label: 'Actions', thClass: 'action' },
];

type ManageTableModule = typeof import('./ManageTable.vue');
type MatomoUrlModule = { default: { hashParsed: Ref<Record<string, unknown>> } };

async function createWrapper(
  props: Record<string, unknown> = {},
  hash: Record<string, unknown> = {},
) {
  vi.resetModules();
  const { default: MatomoUrl } = await import('../MatomoUrl/MatomoUrl') as unknown as MatomoUrlModule;
  MatomoUrl.hashParsed.value = hash;
  const { default: ManageTable } = await import('./ManageTable.vue') as ManageTableModule;

  return mount(ManageTable as never, {
    props: {
      rows: reports,
      columns,
      rowKey: 'id',
      defaultSort: { column: 'id', order: 'asc' },
      hashParam: 'reportsSort',
      persistKey: 'Example.manage',
      rowId: (row: Report) => `report${row.id}`,
      rowClass: 'exampleRow',
      emptyText: 'No reports',
      ...props,
    },
    slots: {
      'cell-actions': '<template #cell-actions="{ row }"><a class="edit">Edit {{ row.name }}</a></template>',
    },
    global: {
      stubs: { ActivityIndicator: { template: '<div class="activityIndicator" />' } },
    },
  });
}

function rowIds(wrapper: Awaited<ReturnType<typeof createWrapper>>): string[] {
  return wrapper.findAll('tbody tr.exampleRow').map((row) => row.attributes('id') as string);
}

function sortIcons(wrapper: Awaited<ReturnType<typeof createWrapper>>): (string | null)[] {
  return wrapper.findAll('thead th').map((th) => {
    const icon = th.find('.manageTable__sortIcon');
    return icon.exists() ? icon.classes().join(' ') : null;
  });
}

function ariaSorts(wrapper: Awaited<ReturnType<typeof createWrapper>>): (string | undefined)[] {
  return wrapper.findAll('thead th').map((th) => th.attributes('aria-sort'));
}

describe('CoreHome/ManageTable', () => {
  beforeEach(() => {
    mocks.fetch.mockReset();
    mocks.post.mockReset();
    mocks.updateHash.mockClear();
    mocks.fetch.mockResolvedValue({ value: false });
    mocks.post.mockResolvedValue({ result: 'success' });
  });

  it('renders a button in each sortable header and plain text in the others', async () => {
    const wrapper = await createWrapper();
    await flushPromises();

    const headers = wrapper.findAll('thead th');
    expect(headers.map((th) => th.classes())).toEqual([['index'], ['name'], ['owner'], ['action']]);
    expect(headers.map((th) => th.find('button').exists())).toEqual([true, true, true, false]);
    expect(headers[0].find('button').attributes('type')).toBe('button');
    expect(headers[3].text()).toBe('Actions');
    expect(ariaSorts(wrapper)).toEqual(['ascending', 'none', 'none', undefined]);
  });

  it('renders the rows in the default order with slot and default cells', async () => {
    const wrapper = await createWrapper();
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report1', 'report2', 'report3']);
    const cells = wrapper.findAll('#report2 td');
    expect(cells.map((td) => td.classes())).toEqual([['index'], ['name'], ['owner'], ['action']]);
    expect(cells[1].text()).toBe('alpha');
    expect(cells[3].find('a.edit').text()).toBe('Edit alpha');
  });

  it('sorts ascending on a new column, then descending, and saves each sort', async () => {
    const wrapper = await createWrapper();
    await flushPromises();

    await wrapper.findAll('thead th')[1].find('button').trigger('click');
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report2', 'report1', 'report3']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'ascending', 'none', undefined]);
    expect(sortIcons(wrapper)).toEqual([
      'manageTable__sortIcon',
      'manageTable__sortIcon manageTable__sortIcon--asc',
      'manageTable__sortIcon',
      null,
    ]);
    expect(mocks.updateHash).toHaveBeenLastCalledWith({ reportsSort: 'name.asc' });
    expect(mocks.post.mock.calls[0][1].preferenceValue).toBe('Example.manage=name.asc');

    await wrapper.findAll('thead th')[1].find('button').trigger('click');
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report3', 'report1', 'report2']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'descending', 'none', undefined]);
    expect(sortIcons(wrapper)).toEqual([
      'manageTable__sortIcon',
      'manageTable__sortIcon manageTable__sortIcon--desc',
      'manageTable__sortIcon',
      null,
    ]);
    expect(mocks.post.mock.calls[1][1].preferenceValue).toBe('Example.manage=name.desc');
  });

  it('keeps empty values last in both directions', async () => {
    const wrapper = await createWrapper({ defaultSort: { column: 'owner', order: 'asc' } });
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report3', 'report1', 'report2']);

    await wrapper.findAll('thead th')[2].find('button').trigger('click');
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report1', 'report3', 'report2']);
  });

  it('shows the loading row until the saved sort has loaded, then uses it', async () => {
    let resolveFetch: (value: unknown) => void = () => undefined;
    mocks.fetch.mockReturnValue(new Promise((resolve) => {
      resolveFetch = resolve;
    }));

    const wrapper = await createWrapper();
    await flushPromises();

    expect(wrapper.find('.activityIndicator').element.closest('tr')!.style.display).not.toBe('none');
    expect(rowIds(wrapper)).toEqual([]);

    resolveFetch({ value: 'Other.manage=id.asc;Example.manage=name.desc' });
    await flushPromises();

    expect(wrapper.find('.activityIndicator').element.closest('tr')!.style.display).toBe('none');
    expect(rowIds(wrapper)).toEqual(['report3', 'report1', 'report2']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'descending', 'none', undefined]);
  });

  it('uses the sort in the hash before the saved sort and does not save it', async () => {
    mocks.fetch.mockResolvedValue({ value: 'Example.manage=name.desc' });
    const wrapper = await createWrapper({}, { reportsSort: 'owner.asc' });
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report3', 'report1', 'report2']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'none', 'ascending', undefined]);
    expect(mocks.post).not.toHaveBeenCalled();
  });

  it('reads a sort in the hash for a column key with a dot', async () => {
    const dotColumns = [
      { key: 'id', label: 'Id', sortable: true, thClass: 'index' },
      { key: 'owner.login', label: 'Owner', sortable: true, thClass: 'owner', sortValue: (row: Report) => row.owner },
    ];
    const wrapper = await createWrapper({ columns: dotColumns }, { reportsSort: 'owner.login.desc' });
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report1', 'report3', 'report2']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'descending']);
  });

  it('shows the previous order again when the browser goes back after a sort', async () => {
    mocks.fetch.mockResolvedValue({ value: 'Example.manage=name.desc' });
    const wrapper = await createWrapper();
    await flushPromises();

    await wrapper.findAll('thead th')[0].find('button').trigger('click');
    await flushPromises();
    expect(ariaSorts(wrapper)).toEqual(['ascending', 'none', 'none', undefined]);

    const { default: MatomoUrl } = await import('../MatomoUrl/MatomoUrl') as unknown as MatomoUrlModule;
    MatomoUrl.hashParsed.value = {};
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report3', 'report1', 'report2']);
    expect(ariaSorts(wrapper)).toEqual(['none', 'descending', 'none', undefined]);
  });

  it('uses the default sort for a malformed value or an unknown column', async () => {
    mocks.fetch.mockResolvedValue({ value: 'Example.manage=actions.desc;broken' });
    const wrapper = await createWrapper({}, { reportsSort: 'unknown.desc' });
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report1', 'report2', 'report3']);
    expect(ariaSorts(wrapper)).toEqual(['ascending', 'none', 'none', undefined]);
  });

  it('does not load or save a sort without a persist key', async () => {
    const wrapper = await createWrapper({ persistKey: undefined });
    await flushPromises();

    await wrapper.findAll('thead th')[1].find('button').trigger('click');
    await flushPromises();

    expect(rowIds(wrapper)).toEqual(['report2', 'report1', 'report3']);
    expect(mocks.fetch).not.toHaveBeenCalled();
    expect(mocks.post).not.toHaveBeenCalled();
  });

  it('shows the empty text when there are no rows', async () => {
    const wrapper = await createWrapper({ rows: [] });
    await flushPromises();

    const emptyRow = wrapper.findAll('tbody tr')[1];
    expect(emptyRow.text()).toBe('No reports');
    expect(emptyRow.element.style.display).not.toBe('none');
  });

  it('shows the loading row and no empty text while the rows load', async () => {
    const wrapper = await createWrapper({ rows: [], loading: true });
    await flushPromises();

    const [loadingRow, emptyRow] = wrapper.findAll('tbody tr');
    expect(loadingRow.element.style.display).not.toBe('none');
    expect(emptyRow.element.style.display).toBe('none');
  });
});
