/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';

const mockPostEvent = vi.hoisted(() => vi.fn());

const mockTranslate = vi.hoisted(() => (key: string, ...args: string[]) => (
  key === 'General_OrCancel' ? `or ${args[0]}Cancel${args[1]}` : key
));

vi.mock('CoreHome', () => ({
  Matomo: {
    idSite: 1,
    postEvent: mockPostEvent,
    helper: {
      lazyScrollTo: vi.fn(),
      htmlDecode: (value: string) => value,
    },
  },
  AjaxHelper: { fetch: vi.fn(), post: vi.fn() },
  translate: mockTranslate,
  ContentBlock: { template: '<div><slot/></div>' },
  ActivityIndicator: { template: '<div/>' },
  Alert: { template: '<div><slot/></div>' },
  VueEntryContainer: { template: '<div/>' },
  ContentTable: {},
  MatomoUrl: {
    urlParsed: { value: {} },
    hashParsed: { value: {} },
    stringify: (params: Record<string, string>) => new URLSearchParams(params).toString(),
  },
  ReportingMenuStore: { reloadMenuItems: vi.fn() },
  externalLink: (url: string) => `<a href="${url}">`,
  NotificationsStore: { show: vi.fn(), remove: vi.fn(), scrollToNotification: vi.fn() },
  NumberFormatter: { formatNumber: (n: number) => `${n}`, formatCurrency: (n: number) => `${n}` },
}));

vi.mock('CorePluginsAdmin', () => ({
  Form: {},
  Field: { template: '<div/>' },
  SaveButton: { template: '<div/>' },
}));

import ManageGoals from './ManageGoals.vue';

async function mountAddGoalForm() {
  const wrapper = mount(ManageGoals, {
    props: {
      showAddGoal: true,
      userCanEditGoals: true,
      goals: {},
    },
    global: {
      config: {
        globalProperties: {
          $sanitize: (html: string) => html,
          translate: mockTranslate,
        },
      },
      stubs: { RecommendGoals: true },
    },
  });
  // mounted() opens the add form, which renders on the next tick
  await nextTick();
  return wrapper;
}

describe('ManageGoals cancel link', () => {
  beforeEach(() => {
    mockPostEvent.mockClear();
  });

  it('keeps the form open when the row around the cancel link is clicked', async () => {
    const wrapper = await mountAddGoalForm();
    expect(wrapper.find('.addEditGoal').isVisible()).toBe(true);

    await wrapper.find('.entityCancel').trigger('click');

    expect(wrapper.find('.addEditGoal').isVisible()).toBe(true);
    expect(mockPostEvent).not.toHaveBeenCalledWith('Goals.cancelForm');
  });

  it('closes the form when the cancel link itself is clicked', async () => {
    const wrapper = await mountAddGoalForm();

    await wrapper.find('.entityCancelLink').trigger('click');

    expect(wrapper.find('.addEditGoal').isVisible()).toBe(false);
    expect(mockPostEvent).toHaveBeenCalledWith('Goals.cancelForm');
  });
});
