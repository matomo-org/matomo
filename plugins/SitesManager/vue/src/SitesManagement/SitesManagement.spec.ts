/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';
import { AjaxHelper } from 'CoreHome';
import SitesManagement from './SitesManagement.vue';

const TOTAL_SITES = 35;

vi.mock('CoreHome', () => {
  const stub = { template: '<div><slot /></div>' };
  return {
    translate: (key: string) => key,
    debounce: (fn: unknown) => fn,
    AjaxHelper: { fetch: vi.fn() },
    ContentBlock: stub,
    ContentIntro: {},
    EnrichedHeadline: stub,
    Matomo: { hasSuperUserAccess: true },
    MatomoDialog: stub,
    MatomoLoader: stub,
    MatomoUrl: { hashQuery: { value: '' }, urlParsed: { value: {} } },
  };
});
vi.mock('CorePluginsAdmin', () => ({}));
vi.mock('../SiteFields/SiteFields.vue', () => ({ default: { template: '<div />' } }));
vi.mock('../SiteTypesStore/SiteTypesStore', () => ({
  default: {
    init: () => undefined,
    fetchAvailableTypes: () => Promise.resolve(),
    getEditSiteIdParameter: () => undefined,
    types: { value: [] },
    isLoading: { value: false },
  },
}));
vi.mock('../TimezoneStore/TimezoneStore', () => ({
  default: {
    init: () => undefined,
    timezoneSupportEnabled: { value: true },
    isLoading: { value: false },
  },
}));
vi.mock('../GlobalSettingsStore/GlobalSettingsStore', () => ({
  default: {
    init: () => undefined,
    globalSettings: { value: {} },
    isLoading: { value: false },
  },
}));

describe('SitesManagement paging', () => {
  async function mountComponent() {
    const ids = Array.from({ length: TOTAL_SITES }, (_, i) => i + 1);
    vi.mocked(AjaxHelper.fetch).mockImplementation(((params: QueryParameters) => {
      if (params.method === 'SitesManager.getSitesIdWithAdminAccess') {
        return Promise.resolve(ids);
      }

      const offset = params.filter_offset as number;
      return Promise.resolve(
        ids.slice(offset, offset + (params.filter_limit as number)).map((idsite) => ({ idsite })),
      );
    }) as unknown as typeof AjaxHelper.fetch);

    const wrapper = mount(SitesManagement, {
      global: {
        config: {
          globalProperties: {
            translate: (key: string) => key,
            externalRawLink: (url: string) => url,
            $sanitize: (value: string) => value,
          } as any,
        },
      },
    });
    await flushPromises();

    const button = (name: string) => wrapper.find(`.paging .${name}`);
    const click = async (name: string) => {
      await button(name).trigger('click');
      await flushPromises();
    };
    const offsets = () => [wrapper.vm.offsetStart, wrapper.vm.offsetEnd];

    return { button, click, offsets };
  }

  it('should go to the last and back to the first page', async () => {
    const { button, click, offsets } = await mountComponent();

    expect(offsets()).toEqual([1, 10]);
    expect(button('first').attributes('disabled')).toBeDefined();
    expect(button('last').attributes('disabled')).toBeUndefined();

    await click('last');

    expect(offsets()).toEqual([31, 35]);
    expect(button('first').attributes('disabled')).toBeUndefined();
    expect(button('last').attributes('disabled')).toBeDefined();

    await click('first');

    expect(offsets()).toEqual([1, 10]);
  });
});
