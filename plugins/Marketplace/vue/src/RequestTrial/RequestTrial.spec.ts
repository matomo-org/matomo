/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';

// reached from the mock factory, which runs before anything declared here would exist
const {
  modalConfirm, ajaxPost, showNotification, closeModal,
} = vi.hoisted(() => ({
  modalConfirm: vi.fn(),
  ajaxPost: vi.fn(() => Promise.resolve(true)),
  showNotification: vi.fn(),
  closeModal: vi.fn(),
}));

// Send request closes the Materialize modal itself
vi.stubGlobal('$', () => ({ closest: () => ({ modal: closeModal }) }));

// Pulled in dynamically: a vi.mock() factory is hoisted above the file's own imports.
vi.mock('CoreHome', async () => ({
  ...(await import('../testCoreHomeMock')).coreHomeMock(),
  Matomo: {
    helper: {
      modalConfirm,
      // what the browser's htmlDecode does to the one entity the specs use
      htmlDecode: (value: string) => value.replace(/&amp;/g, '&'),
    },
  },
  AjaxHelper: { post: ajaxPost },
  NotificationsStore: { show: showNotification, scrollToNotification: vi.fn() },
}));

/* eslint-disable import/first */
import RequestTrial from './RequestTrial.vue';
import { makePlugin } from '../testMarketplaceFixtures';
import { ApiResponseError, translateStub } from '../testCoreHomeMock';
import { PluginCard } from '../types';

function mountDialog(plugin: Partial<PluginCard>) {
  return mount(RequestTrial, {
    props: { modelValue: makePlugin(plugin) },
    global: { mocks: { translate: translateStub } },
  });
}

/** Opens the dialog for the plugin, as a card's button does, and returns its Send request handler. */
async function openDialog(plugin: Partial<PluginCard>) {
  const wrapper = mount(RequestTrial, {
    props: { modelValue: null },
    global: { mocks: { translate: translateStub } },
  });
  await wrapper.setProps({ modelValue: makePlugin({ displayName: 'Funnels', ...plugin }) });
  const [, handles, options] = modalConfirm.mock.calls[modalConfirm.mock.calls.length - 1];

  return {
    wrapper,
    sendRequest: handles.validation as () => void,
    // Materialize runs onCloseEnd only once the closing animation is over
    startClosing: options.onCloseStart as () => void,
  };
}

describe('Marketplace/RequestTrial', () => {
  beforeEach(() => {
    modalConfirm.mockClear();
    closeModal.mockClear();
    ajaxPost.mockClear();
    ajaxPost.mockImplementation(() => Promise.resolve(true));
    showNotification.mockClear();
  });

  it('asks for a trial of a premium plugin', () => {
    const wrapper = mountDialog({ displayName: 'Funnels', canTrialBeRequested: true });
    expect(wrapper.find('h2').text()).toBe('Marketplace_RequestTrialTitle:Funnels');
    expect(wrapper.find('p').text()).toBe('Marketplace_RequestTrialIntro');
  });

  it('asks for an install of a free plugin', () => {
    const wrapper = mountDialog({ displayName: 'Funnels', canInstallBeRequested: true });
    expect(wrapper.find('h2').text()).toBe('Marketplace_RequestInstallTitle:Funnels');
    expect(wrapper.find('p').text()).toBe('Marketplace_RequestInstallIntro');
  });

  it('offers an optional message, Cancel and Send request', () => {
    const wrapper = mountDialog({});
    expect(wrapper.find('label').text()).toBe('Marketplace_RequestMessageLabel');
    expect(wrapper.find('textarea').attributes('placeholder'))
      .toBe('Marketplace_RequestMessagePlaceholder');
    expect(wrapper.find('input[role="no"]').attributes('value')).toBe('General_Cancel');
    expect(wrapper.find('input[role="validation"]').attributes('value'))
      .toBe('Marketplace_SendRequest');
  });

  it('sends a trial request with the message, then says where to follow it', async () => {
    const { wrapper, sendRequest } = await openDialog({ canTrialBeRequested: true });
    await wrapper.find('textarea').setValue('We need it for the videos');

    sendRequest();
    await flushPromises();

    expect(ajaxPost).toHaveBeenCalledWith(
      { module: 'API', method: 'Marketplace.requestTrial' },
      { pluginName: 'Funnels', message: 'We need it for the videos' },
      { createErrorNotification: false },
    );
    expect(showNotification.mock.calls[0][0].message).toBe(
      'Marketplace_PluginRequestSent:<a href="?module=Marketplace&action=manageRequests&idSite=1">,</a>',
    );
    expect(wrapper.emitted('trialRequested')).toHaveLength(1);
    expect(closeModal).toHaveBeenCalledWith('close');
  });

  it('sends an install request for a free plugin', async () => {
    const { sendRequest } = await openDialog({ canInstallBeRequested: true });

    sendRequest();

    expect(ajaxPost.mock.calls[0][0])
      .toEqual({ module: 'API', method: 'Marketplace.requestInstall' });
  });

  it('puts the focus in the message box once the dialog is open', async () => {
    await openDialog({});
    const options = modalConfirm.mock.calls[modalConfirm.mock.calls.length - 1][2];
    expect(options.focusSelector).toBe('#requestPluginMessage');
    expect(options.classes).toBe('pluginRequestModal');
  });

  it('keeps the dialog and the message when the request cannot be sent, and says why', async () => {
    ajaxPost.mockRejectedValueOnce(new Error('Something went wrong'));
    const { wrapper, sendRequest } = await openDialog({ canTrialBeRequested: true });
    await wrapper.find('textarea').setValue('We need it for the videos');

    sendRequest();
    await flushPromises();

    expect(closeModal).not.toHaveBeenCalled();
    expect(showNotification).not.toHaveBeenCalled();
    expect(wrapper.emitted('trialRequested')).toBeUndefined();
    expect((wrapper.find('textarea').element as HTMLTextAreaElement).value)
      .toBe('We need it for the videos');
    expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');
  });

  it('shows the reason the server gave for refusing the request', async () => {
    ajaxPost.mockRejectedValueOnce(new ApiResponseError('Already requested &amp; pending'));
    const { wrapper, sendRequest } = await openDialog({});

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text()).toBe('Already requested & pending');
  });

  it('says the request could not be sent when the request timed out', async () => {
    ajaxPost.mockRejectedValueOnce(new Error('Request was possibly aborted'));
    const { wrapper, sendRequest } = await openDialog({});

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');
    expect(wrapper.find('#requestPluginError').attributes('role')).toBeUndefined();
  });

  it('does not show the message of a failure the API did not report', async () => {
    ajaxPost.mockRejectedValueOnce(new Error('Unexpected token < in JSON at position 0'));
    const { wrapper, sendRequest } = await openDialog({});

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');
  });

  it('reports a failure as a notification when the dialog was closing while sending', async () => {
    let fail: (error: Error) => void = () => undefined;
    ajaxPost.mockReturnValueOnce(new Promise((resolve, reject) => {
      fail = reject;
    }));
    const { sendRequest, startClosing } = await openDialog({});

    sendRequest();
    startClosing();
    fail(new Error('Something went wrong'));
    await flushPromises();

    expect(showNotification).toHaveBeenCalledWith(expect.objectContaining({
      message: 'Marketplace_PluginRequestSendFailed',
      context: 'error',
    }));
  });

  it('leaves a dialog opened for another plugin alone when an earlier request succeeds', async () => {
    let succeed: (value: boolean) => void = () => undefined;
    ajaxPost.mockReturnValueOnce(new Promise((resolve) => {
      succeed = resolve;
    }));
    const { wrapper, sendRequest } = await openDialog({});

    sendRequest();
    await wrapper.setProps({ modelValue: null });
    await wrapper.setProps({ modelValue: makePlugin({ name: 'Other' }) });
    const sendOther = modalConfirm.mock.calls[modalConfirm.mock.calls.length - 1][1].validation;
    succeed(true);
    await flushPromises();

    expect(closeModal).not.toHaveBeenCalled();
    expect(wrapper.emitted('trialRequested')).toHaveLength(1);

    sendOther();
    expect(ajaxPost).toHaveBeenCalledTimes(2);
  });

  it('counts a non-breaking space at the end of the message, as the server does', async () => {
    const { wrapper, sendRequest } = await openDialog({});
    await wrapper.find('textarea').setValue(`${'a'.repeat(1000)} `);

    sendRequest();

    expect(wrapper.find('#requestPluginError').text())
      .toBe('Marketplace_PluginRequestNoteTooLong:1001,1000');
    expect(ajaxPost).not.toHaveBeenCalled();
  });

  it('says the request could not be sent when the server gave no reason', async () => {
    ajaxPost.mockRejectedValueOnce(new Error(''));
    const { wrapper, sendRequest } = await openDialog({});

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');
  });

  it('lets the request be sent again once a request that never answers is given up on', async () => {
    vi.useFakeTimers();
    try {
      ajaxPost.mockReturnValueOnce(new Promise(() => undefined));
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);

      expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');
      sendRequest();
      expect(ajaxPost).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('ignores a request given up on that fails while the retry is on its way', async () => {
    vi.useFakeTimers();
    try {
      let failFirst: (error: Error) => void = () => undefined;
      ajaxPost.mockReturnValueOnce(new Promise((resolve, reject) => {
        failFirst = reject;
      }));
      ajaxPost.mockReturnValueOnce(new Promise(() => undefined));
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);
      sendRequest();
      failFirst(new ApiResponseError('Marketplace_PluginAlreadyRequested'));
      await flushPromises();

      expect(closeModal).not.toHaveBeenCalled();
      expect(showNotification).not.toHaveBeenCalled();
      expect(wrapper.emitted('trialRequested')).toBeUndefined();
      expect(wrapper.find('#requestPluginError').text()).toBe('');
      sendRequest();
      expect(ajaxPost).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('reports a request given up on that succeeds later', async () => {
    vi.useFakeTimers();
    try {
      let answerFirst: (value: boolean) => void = () => undefined;
      ajaxPost.mockReturnValueOnce(new Promise((resolve) => {
        answerFirst = resolve;
      }));
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);
      expect(wrapper.find('#requestPluginError').text()).toBe('Marketplace_PluginRequestSendFailed');

      answerFirst(true);
      await flushPromises();

      expect(closeModal).toHaveBeenCalled();
      expect(showNotification).toHaveBeenCalledWith(expect.objectContaining({ context: 'success' }));
      expect(wrapper.emitted('trialRequested')).toHaveLength(1);
    } finally {
      vi.useRealTimers();
    }
  });

  it('ignores a retry failing after a request given up on went through', async () => {
    vi.useFakeTimers();
    try {
      let answerFirst: (value: boolean) => void = () => undefined;
      let failRetry: (error: Error) => void = () => undefined;
      ajaxPost.mockReturnValueOnce(new Promise((resolve) => {
        answerFirst = resolve;
      }));
      ajaxPost.mockReturnValueOnce(new Promise((resolve, reject) => {
        failRetry = reject;
      }));
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);
      sendRequest();
      answerFirst(true);
      await flushPromises();
      failRetry(new ApiResponseError('Marketplace_PluginAlreadyRequested'));
      await flushPromises();

      expect(showNotification).not.toHaveBeenCalledWith(expect.objectContaining({ context: 'error' }));
      expect(wrapper.find('#requestPluginError').text()).toBe('');
      expect(wrapper.emitted('trialRequested')).toHaveLength(1);
    } finally {
      vi.useRealTimers();
    }
  });

  it('reports once when a retry and the request given up on both go through', async () => {
    vi.useFakeTimers();
    try {
      let answerFirst: (value: boolean) => void = () => undefined;
      ajaxPost.mockReturnValueOnce(new Promise((resolve) => {
        answerFirst = resolve;
      }));
      ajaxPost.mockResolvedValueOnce(true);
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);
      sendRequest();
      await flushPromises();
      answerFirst(true);
      await flushPromises();

      expect(showNotification).toHaveBeenCalledTimes(1);
      expect(wrapper.emitted('trialRequested')).toHaveLength(1);
    } finally {
      vi.useRealTimers();
    }
  });

  it('does not report a retry that times out after the request given up on went through', async () => {
    vi.useFakeTimers();
    try {
      let answerFirst: (value: boolean) => void = () => undefined;
      ajaxPost.mockReturnValueOnce(new Promise((resolve) => {
        answerFirst = resolve;
      }));
      ajaxPost.mockReturnValueOnce(new Promise(() => undefined));
      const { wrapper, sendRequest } = await openDialog({});

      sendRequest();
      await vi.advanceTimersByTimeAsync(30000);
      sendRequest();
      answerFirst(true);
      await flushPromises();
      await vi.advanceTimersByTimeAsync(30000);

      expect(showNotification).not.toHaveBeenCalledWith(expect.objectContaining({ context: 'error' }));
      expect(wrapper.find('#requestPluginError').text()).toBe('');
    } finally {
      vi.useRealTimers();
    }
  });

  it('sends once while a request is on its way', async () => {
    ajaxPost.mockReturnValueOnce(new Promise(() => undefined));
    const { sendRequest } = await openDialog({});

    sendRequest();
    sendRequest();

    expect(ajaxPost).toHaveBeenCalledTimes(1);
  });

  it('keeps the dialog open and says so when the message is too long', async () => {
    const { wrapper, sendRequest } = await openDialog({});
    await wrapper.find('textarea').setValue('😀'.repeat(1001));

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text())
      .toBe('Marketplace_PluginRequestNoteTooLong:1001,1000');
    expect(wrapper.find('textarea').attributes('aria-invalid')).toBe('true');
    expect(ajaxPost).not.toHaveBeenCalled();
    expect(closeModal).not.toHaveBeenCalled();
  });

  it('accepts a message of exactly the limit', async () => {
    const { wrapper, sendRequest } = await openDialog({});
    await wrapper.find('textarea').setValue(`  ${'😀'.repeat(1000)}  `);

    sendRequest();
    await flushPromises();

    expect(wrapper.find('#requestPluginError').text()).toBe('');
    expect(ajaxPost).toHaveBeenCalled();
  });

  it('starts each request with an empty message', async () => {
    const { wrapper } = await openDialog({});
    await wrapper.find('textarea').setValue('An earlier note');

    await wrapper.setProps({ modelValue: null });
    await wrapper.setProps({ modelValue: makePlugin({ name: 'Other' }) });

    expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('');
  });
});
