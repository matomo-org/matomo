/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { mount } from '@vue/test-utils';
import WidgetByDimensionContainer from './WidgetByDimensionContainer.vue';
import MatomoUrl from '../MatomoUrl/MatomoUrl';
import Matomo from '../Matomo/Matomo';

function makeWidget(uniqueId: string, name: string, order: number) {
  return {
    uniqueId,
    name,
    order,
    parameters: { module: 'Widgetize', action: name },
    subcategory: { id: 'Referrers', name: 'Referrers', order: 1 },
  };
}

const widgets = [
  makeWidget('widgetChannelType', 'Channel Type', 1),
  makeWidget('widgetWebsites', 'Websites', 2),
  makeWidget('widgetCampaigns', 'Campaigns', 3),
];

function setHash(category: string, subcategory: string, extra = '') {
  MatomoUrl.url.value = new URL(
    `http://localhost/index.php#?category=${category}&subcategory=${subcategory}${extra}`,
  );
}

function mountContainer(widgetList = widgets) {
  return mount(WidgetByDimensionContainer, {
    props: { widgets: widgetList },
    global: { stubs: { WidgetLoader: true } },
  });
}

function activeDimension(wrapper: ReturnType<typeof mountContainer>) {
  return wrapper.find('.reportDimension.activeDimension .dimension').text();
}

describe('CoreHome/WidgetByDimensionContainer', () => {
  afterEach(() => {
    MatomoUrl.url.value = new URL('http://localhost/index.php');
  });

  it('selects the first dimension by default', () => {
    setHash('Goals_Goals', 'goalsByReferrers');
    const wrapper = mountContainer();

    expect(activeDimension(wrapper)).toBe('Channel Type');
    wrapper.unmount();
  });

  it('keeps the selected dimension when the page is reloaded for another date or segment', async () => {
    setHash('Goals_Goals', 'keepSelection', '&period=day&date=yesterday');
    const first = mountContainer();
    await first.findAll('.reportDimension')[1].trigger('click');
    expect(activeDimension(first)).toBe('Websites');
    first.unmount();

    setHash('Goals_Goals', 'keepSelection', '&period=day&date=today&segment=browserCode%3D%3DFF');
    const second = mountContainer();

    expect(activeDimension(second)).toBe('Websites');
    second.unmount();
  });

  it('falls back to the first dimension for another subcategory', async () => {
    setHash('Goals_Goals', 'otherSubcategoryA');
    const first = mountContainer();
    await first.findAll('.reportDimension')[2].trigger('click');
    first.unmount();

    setHash('Goals_Goals', 'otherSubcategoryB');
    const second = mountContainer();

    expect(activeDimension(second)).toBe('Channel Type');
    second.unmount();
  });

  it('selects the first dimension again after the user went to another page and came back', async () => {
    setHash('Goals_Goals', 'leaveAndReturn');
    const first = mountContainer();
    await first.findAll('.reportDimension')[1].trigger('click');
    first.unmount();

    // the other page has no dimension container, only the page change event
    setHash('General_Visitors', 'General_Overview');
    Matomo.postEvent('matomoPageChange', {});

    setHash('Goals_Goals', 'leaveAndReturn');
    const second = mountContainer();

    expect(activeDimension(second)).toBe('Channel Type');
    second.unmount();
  });

  it('does not remember the dimension outside a reporting page (e.g. widgetized)', async () => {
    MatomoUrl.url.value = new URL('http://localhost/index.php?module=Widgetize&action=iframe');
    const first = mountContainer();
    await first.findAll('.reportDimension')[1].trigger('click');
    first.unmount();

    const second = mountContainer();

    expect(activeDimension(second)).toBe('Channel Type');
    second.unmount();
  });

  it('falls back to the first dimension when the stored dimension is no longer shown', async () => {
    setHash('Goals_Goals', 'removedWidget');
    const first = mountContainer();
    await first.findAll('.reportDimension')[2].trigger('click');
    first.unmount();

    const second = mountContainer(widgets.slice(0, 2));

    expect(activeDimension(second)).toBe('Channel Type');
    second.unmount();
  });
});
