/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */
import { mount } from '@vue/test-utils';
import VueEntryContainer from './VueEntryContainer.vue';

jest.mock('../Matomo/Matomo', () => ({
  __esModule: true,
  default: {
    helper: {
      compileVueEntryComponents: jest.fn(),
      destroyVueComponent: jest.fn(),
    },
  },
}));

describe('CoreHome/VueEntryContainer', () => {
  it('should render the given html', () => {
    const wrapper = mount(VueEntryContainer, {
      props: { html: '<div class="report"><span class="label">Plain label</span></div>' },
    });

    expect(wrapper.find('.report .label').text()).toBe('Plain label');
  });

  it('should render mustache delimiters in the html as text instead of evaluating them', () => {
    const wrapper = mount(VueEntryContainer, {
      props: { html: '<span class="label">{{ 7 * 7 }} and {{{ 1 + 1 }}}</span>' },
    });

    const label = wrapper.find('.label').text();
    expect(label).toBe('{{ 7 * 7 }} and {{{ 1 + 1 }}}');
    expect(label).not.toContain('49');
  });
});
