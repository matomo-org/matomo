/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { mount } from '@vue/test-utils';
import { AjaxHelper } from 'CoreHome';

vi.mock('CoreHome', () => ({
  AjaxHelper: { post: vi.fn() },
}));

import SurveyBanner from './SurveyBanner.vue';

const banner = {
  campaignId: 'survey-1',
  bannerText: '<b>Help us</b>',
  ctaText: 'Go to Survey',
  surveyUrl: 'https://survey.example.org/s',
};

function mountBanner() {
  return mount(SurveyBanner, {
    props: { banner },
    global: {
      config: {
        globalProperties: {
          translate: (key: string) => key,
          $sanitizeUrl: (url: string) => url,
        } as never,
      },
    },
  });
}

describe('Feedback/SurveyBanner.vue', () => {
  beforeEach(() => {
    vi.mocked(AjaxHelper.post).mockClear();
  });

  it('shows the banner text literally and opens the survey in a new tab', () => {
    const wrapper = mountBanner();

    expect(wrapper.find('.surveyBanner__text').text()).toBe('<b>Help us</b>');
    expect(wrapper.find('.surveyBanner__text b').exists()).toBe(false);
    const cta = wrapper.find('a.surveyBanner__cta');
    expect(cta.attributes()).toMatchObject({ href: banner.surveyUrl, target: '_blank', rel: 'noopener noreferrer' });
  });

  it('marks the call to action as an external link with a hidden icon after its label', () => {
    const cta = mountBanner().find('a.surveyBanner__cta');

    expect(cta.text()).toBe('Go to Survey');
    expect(cta.element.lastElementChild?.matches('.icon-outlink[aria-hidden="true"]')).toBe(true);
  });

  it.each(['a.surveyBanner__cta', 'button.surveyBanner__dismiss'])('dismisses once when %s is used', async (selector) => {
    const wrapper = mountBanner();

    await wrapper.find(selector).trigger('click');

    expect(wrapper.find('.surveyBanner').exists()).toBe(false);
    expect(AjaxHelper.post).toHaveBeenCalledTimes(1);
    expect(AjaxHelper.post).toHaveBeenCalledWith(
      { method: 'Feedback.dismissSurveyCampaign' },
      { campaignId: 'survey-1' },
    );
  });
});
