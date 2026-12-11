/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { mount } from '@vue/test-utils';

vi.mock('CoreHome', async () => {
  const { defineComponent, h } = await import('vue');

  return {
    AjaxHelper: {
      fetch: vi.fn(() => new Promise(() => {})),
    },
    Alert: defineComponent({
      setup(props, { slots }) {
        return () => h('div', { class: 'alert' }, slots.default?.());
      },
    }),
    Matomo: {
      postEvent: vi.fn(),
    },
    MatomoLoader: defineComponent({
      setup() {
        return () => h('div');
      },
    }),
    MatomoUrl: {
      parsed: { value: {} },
      hashParsed: { value: {} },
      stringify: () => '',
    },
    tooltipContent: vi.fn(),
  };
});

vi.mock('../AutoRefreshWidget/AutoRefreshController', () => ({
  AutoRefreshController: class {
    start() {}

    stop() {}

    schedule() {}

    update() {}

    destroy() {}
  },
}));

import LiveWidget from './LiveWidget.vue';

function mountComponent(props = {}) {
  return mount(LiveWidget, {
    props,
    global: {
      mocks: {
        translate: (key: string) => key,
      },
    },
  });
}

describe('Live/LiveWidget', () => {
  it('shows no consented visits notice when every visit is listed', () => {
    const wrapper = mountComponent();

    expect(wrapper.find('.alert').exists()).toBe(false);
    wrapper.unmount();
  });

  it('tells that the website only lists the visits of visitors who gave consent', () => {
    const wrapper = mountComponent({ consentedVisitsOnly: true });

    expect(wrapper.find('.alert').text()).toBe('Live_OnlyConsentedVisitsShown');
    wrapper.unmount();
  });

  it('tells that only some of the websites shown list the visits of visitors who gave consent', () => {
    const wrapper = mountComponent({
      consentedVisitsOnly: true,
      consentedVisitsOnlyForSomeWebsites: true,
    });

    expect(wrapper.find('.alert').text()).toBe('Live_OnlyConsentedVisitsShownForSomeWebsites');
    wrapper.unmount();
  });
});
