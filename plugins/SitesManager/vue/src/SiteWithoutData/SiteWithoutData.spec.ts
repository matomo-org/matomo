/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount, VueWrapper } from '@vue/test-utils';

// vi.mock factories are hoisted above this file's own statements, so anything they close over has
// to be hoisted with them or it is not initialised by the time the factory runs.
const { fetch } = vi.hoisted(() => ({ fetch: vi.fn() }));

vi.mock('CoreHome', async () => {
  const { ref } = await import('vue');
  // the real encoding, so the edit link is tested with what the browser will actually get
  const { default: RealMatomoUrl } = await import('../../../../CoreHome/vue/src/MatomoUrl/MatomoUrl');

  return {
    translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
    AjaxHelper: { fetch },
    ActivityIndicator: {
      name: 'ActivityIndicator',
      props: ['loading', 'loadingMessage'],
      template: '<div v-if="loading" class="loader" />',
    },
    VueEntryContainer: { name: 'VueEntryContainer', props: ['html'], template: '<div />' },
    Matomo: { idSite: 12 },
    MatomoUrl: {
      hashParsed: ref({}),
      urlParsed: ref({ idSite: '12', period: 'day', date: 'yesterday' }),
      updateHash: vi.fn(),
      stringify: (params: QueryParameters) => RealMatomoUrl.stringify(params),
    },
  };
});

import { MatomoUrl } from 'CoreHome';
import SiteWithoutData from './SiteWithoutData.vue';

const DETECTION_TIMEOUT_MS = 30000;

function method(id: string) {
  return {
    id,
    name: id,
    type: 1,
    content: `<p>${id}</p>`,
    icon: `${id}.svg`,
    priority: 1,
    wasDetected: false,
    recommendationTitle: `Use ${id}`,
    recommendationText: `${id} text`,
    recommendationButton: `Install ${id}`,
  };
}

function methodsResponse(extra: Record<string, unknown> = {}) {
  return {
    trackingMethods: [method('Integrations'), method('Other')],
    recommendedMethod: method('WordPress'),
    detectionFailed: false,
    canEditSite: true,
    ...extra,
  };
}

type Handler = (params: QueryParameters) => Promise<unknown>;

// Routes AjaxHelper.fetch calls: the "has data yet" poll never resolves so it stays out of the way,
// the tracking methods calls are answered by the given handler.
function routeFetch(handler: Handler) {
  fetch.mockImplementation((params: QueryParameters) => {
    if (params.method === 'Live.getMostRecentVisitsDateTime') {
      return new Promise(() => {});
    }

    return handler(params);
  });
}

function trackingMethodCalls() {
  return fetch.mock.calls.filter(([params]) => params.action === 'getTrackingMethodsForSite');
}

function mountComponent(): VueWrapper {
  return mount(SiteWithoutData, {
    global: {
      mocks: {
        translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
        $sanitizeUrl: (url: string) => url,
      },
    },
  });
}

describe('SitesManager/SiteWithoutData', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    fetch.mockReset();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    MatomoUrl.urlParsed.value = { idSite: '12', period: 'day', date: 'yesterday' };
  });

  it('shows the detected recommendation without a failure notice', async () => {
    routeFetch(() => Promise.resolve(methodsResponse()));

    const wrapper = mountComponent();
    await flushPromises();

    expect(wrapper.find('.loader').exists()).toBe(false);
    expect(wrapper.find('#start-tracking-detection h2').text()).toBe('Use WordPress');
    expect(wrapper.find('#start-tracking-detection-failed').exists()).toBe(false);
    expect(wrapper.findAll('#start-tracking-method-list .list-entry')).toHaveLength(2);
    expect(trackingMethodCalls()).toHaveLength(1);
    expect(trackingMethodCalls()[0][0].skipDetection).toBeUndefined();
  });

  it('explains a failed site fetch reported by the server and still lists the methods', async () => {
    routeFetch(() => Promise.resolve(methodsResponse({ detectionFailed: true })));

    const wrapper = mountComponent();
    await flushPromises();

    const notice = wrapper.find('#start-tracking-detection-failed');
    expect(notice.text()).toContain('SitesManager_SiteWithoutDataDetectionFailedText');
    expect(notice.find('#start-tracking-detection-retry').exists()).toBe(true);
    expect(notice.find('#start-tracking-detection-edit-url').attributes('href'))
      .toBe('?module=SitesManager&action=index&idSite=12&period=day&date=yesterday#/?editsiteid=12');
    expect(wrapper.findAll('#start-tracking-method-list .list-entry')).toHaveLength(2);
  });

  it('encodes special characters of the URL parameters in the edit link', async () => {
    MatomoUrl.urlParsed.value = {
      idSite: '12&editsiteid=99',
      period: 'range',
      date: '2026-01-01,2026-01-31&module=CoreAdminHome#x y',
    };
    routeFetch(() => Promise.resolve(methodsResponse({ detectionFailed: true })));

    const wrapper = mountComponent();
    await flushPromises();

    const href = wrapper.find('#start-tracking-detection-edit-url').attributes('href');
    expect(href).toBe(
      '?module=SitesManager&action=index&idSite=12%26editsiteid%3D99&period=range'
      + '&date=2026-01-01,2026-01-31%26module%3DCoreAdminHome%23x%20y'
      + '#/?editsiteid=12%26editsiteid%3D99',
    );

    // no value can add a parameter or end the query early
    const [query, hash] = href!.slice(1).split('#/?');
    expect(Object.fromEntries(new URLSearchParams(query))).toEqual({
      module: 'SitesManager',
      action: 'index',
      idSite: '12&editsiteid=99',
      period: 'range',
      date: '2026-01-01,2026-01-31&module=CoreAdminHome#x y',
    });
    expect(Object.fromEntries(new URLSearchParams(hash))).toEqual({ editsiteid: '12&editsiteid=99' });
  });

  it('hides the edit link from users who cannot edit the site', async () => {
    routeFetch(() => Promise.resolve(
      methodsResponse({ detectionFailed: true, canEditSite: false }),
    ));

    const wrapper = mountComponent();
    await flushPromises();

    expect(wrapper.find('#start-tracking-detection-failed').exists()).toBe(true);
    expect(wrapper.find('#start-tracking-detection-edit-url').exists()).toBe(false);
  });

  it('falls back to the manual methods when the detection request fails', async () => {
    routeFetch((params) => (params.skipDetection
      ? Promise.resolve(methodsResponse({ recommendedMethod: method('Matomo') }))
      : Promise.reject(new Error('Something went wrong'))));

    const wrapper = mountComponent();
    await flushPromises();

    expect(trackingMethodCalls()).toHaveLength(2);
    expect(trackingMethodCalls()[1][0].skipDetection).toBe(1);
    expect(wrapper.find('.loader').exists()).toBe(false);
    expect(wrapper.find('#start-tracking-detection-failed').text())
      .toContain('SitesManager_SiteWithoutDataDetectionFailedText');
    expect(wrapper.find('#start-tracking-detection h2').text()).toBe('Use Matomo');
    expect(wrapper.findAll('#start-tracking-method-list .list-entry')).toHaveLength(2);
  });

  it('gives up on a detection request that never finishes', async () => {
    const signals: AbortSignal[] = [];
    type FetchOptions = { abortController: AbortController };
    fetch.mockImplementation((params: QueryParameters, options: FetchOptions) => {
      if (params.method === 'Live.getMostRecentVisitsDateTime') {
        return new Promise(() => {});
      }

      signals.push(options.abortController.signal);

      // like an aborted or dropped request in AjaxHelper: the promise never settles
      return params.skipDetection ? Promise.resolve(methodsResponse()) : new Promise(() => {});
    });

    const wrapper = mountComponent();
    await flushPromises();

    expect(wrapper.find('.loader').exists()).toBe(true);

    await vi.advanceTimersByTimeAsync(DETECTION_TIMEOUT_MS);
    await flushPromises();

    expect(signals[0].aborted).toBe(true);
    expect(trackingMethodCalls()).toHaveLength(2);
    expect(wrapper.find('.loader').exists()).toBe(false);
    expect(wrapper.find('#start-tracking-detection-failed').exists()).toBe(true);
    expect(wrapper.findAll('#start-tracking-method-list .list-entry')).toHaveLength(2);
  });

  it('offers a retry when the methods cannot be loaded at all, and clears the notice once it works', async () => {
    routeFetch(() => Promise.reject(new Error('Something went wrong')));

    const wrapper = mountComponent();
    await flushPromises();

    const notice = wrapper.find('#start-tracking-detection-failed');
    expect(wrapper.find('.loader').exists()).toBe(false);
    expect(notice.text()).toContain('General_ErrorRequest');
    expect(notice.find('#start-tracking-detection-edit-url').exists()).toBe(false);
    expect(wrapper.find('#start-tracking-method-list').exists()).toBe(false);

    routeFetch(() => Promise.resolve(methodsResponse()));
    await wrapper.find('#start-tracking-detection-retry').trigger('click');
    await flushPromises();

    expect(trackingMethodCalls()).toHaveLength(3);
    expect(wrapper.find('#start-tracking-detection-failed').exists()).toBe(false);
    expect(wrapper.find('#start-tracking-detection h2').text()).toBe('Use WordPress');
    expect(wrapper.findAll('#start-tracking-method-list .list-entry')).toHaveLength(2);
  });

  it('starts checking for tracked data only once, however often detection is retried', async () => {
    routeFetch(() => Promise.reject(new Error('Something went wrong')));

    const wrapper = mountComponent();
    await flushPromises();
    await wrapper.find('#start-tracking-detection-retry').trigger('click');
    await flushPromises();

    const dataChecks = fetch.mock.calls.filter(([params]) => params.method === 'Live.getMostRecentVisitsDateTime');
    expect(dataChecks).toHaveLength(1);
  });

  it('clears the edit link when a retry fails completely', async () => {
    routeFetch(() => Promise.resolve(methodsResponse({ detectionFailed: true })));

    const wrapper = mountComponent();
    await flushPromises();

    expect(wrapper.find('#start-tracking-detection-edit-url').exists()).toBe(true);

    routeFetch(() => Promise.reject(new Error('Something went wrong')));
    await wrapper.find('#start-tracking-detection-retry').trigger('click');
    await flushPromises();

    expect(wrapper.find('#start-tracking-detection-failed').text()).toContain('General_ErrorRequest');
    expect(wrapper.find('#start-tracking-detection-edit-url').exists()).toBe(false);
  });

  it('stops checking for tracked data when the screen is left while detection is pending', async () => {
    const propagateNewPage = vi.fn();
    vi.stubGlobal('broadcast', { propagateNewPage });

    let respondToDataCheck: (response: unknown) => void = () => {};
    fetch.mockImplementation((params: QueryParameters) => {
      if (params.method === 'Live.getMostRecentVisitsDateTime') {
        return new Promise((resolve) => {
          respondToDataCheck = resolve;
        });
      }

      // detection is still running
      return new Promise(() => {});
    });
    const dataChecks = () => fetch.mock.calls
      .filter(([params]) => params.method === 'Live.getMostRecentVisitsDateTime');

    const wrapper = mountComponent();
    await flushPromises();

    // first check finds nothing yet, so the next one is scheduled
    respondToDataCheck({ value: '' });
    await flushPromises();
    expect(dataChecks()).toHaveLength(1);

    // a check that is in flight when the screen is left must not reload the page either
    await vi.advanceTimersByTimeAsync(1000);
    expect(dataChecks()).toHaveLength(2);

    wrapper.unmount();

    respondToDataCheck({ value: '2026-12-11 10:00:00' });
    await flushPromises();
    await vi.advanceTimersByTimeAsync(60000);

    expect(propagateNewPage).not.toHaveBeenCalled();
    expect(dataChecks()).toHaveLength(2);
  });

  it('stops the scheduled check for tracked data when the screen is left', async () => {
    let respondToDataCheck: (response: unknown) => void = () => {};
    fetch.mockImplementation((params: QueryParameters) => {
      if (params.method === 'Live.getMostRecentVisitsDateTime') {
        return new Promise((resolve) => {
          respondToDataCheck = resolve;
        });
      }

      return new Promise(() => {});
    });
    const dataChecks = () => fetch.mock.calls
      .filter(([params]) => params.method === 'Live.getMostRecentVisitsDateTime');

    const wrapper = mountComponent();
    await flushPromises();

    respondToDataCheck({ value: '' });
    await flushPromises();

    wrapper.unmount();
    await vi.advanceTimersByTimeAsync(60000);

    expect(dataChecks()).toHaveLength(1);
  });
});
