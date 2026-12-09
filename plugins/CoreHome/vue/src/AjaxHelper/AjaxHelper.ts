/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/* eslint-disable max-classes-per-file */

import jqXHR = JQuery.jqXHR;
import MatomoUrl from '../MatomoUrl/MatomoUrl';
import {
  isCanonicalQueryParameterName,
  reportUnsupportedQueryParameterName,
} from '../MatomoUrl/queryParameterNames';
import Matomo from '../Matomo/Matomo';
import { setCookie } from '../CookieHelper/CookieHelper';
import { Periods, Range } from '../Periods';

export interface AjaxOptions {
  withTokenInUrl?: boolean;
  postParams?: QueryParameters;
  headers?: Record<string, string>;
  format?: string;
  createErrorNotification?: boolean;
  abortController?: AbortController;
  returnResponseObject?: boolean;
  errorElement?: HTMLElement|JQuery|string;
  redirectOnSuccess?: QueryParameters|boolean;
  abortable?: boolean;
}

interface ErrorResponse {
  result: string;
  message: string;
}

const { $ } = window;

window.globalAjaxQueue = [] as unknown as GlobalAjaxQueue;
window.globalAjaxQueue.active = 0;

window.globalAjaxQueue.clean = function globalAjaxQueueClean() {
  for (let i = this.length; i >= 0; i -= 1) {
    if (!this[i] || this[i]!.readyState === 4) {
      this.splice(i, 1);
    }
  }
};

window.globalAjaxQueue.push = function globalAjaxQueuePush(...args: (XMLHttpRequest|null)[]) {
  this.active += args.length;

  // cleanup ajax queue
  this.clean();

  // call original array push
  return Array.prototype.push.call(this, ...args);
};

window.globalAjaxQueue.abort = function globalAjaxQueueAbort() {
  // abort all queued requests if possible
  this.forEach((x) => x && x.abort && x.abort());

  // remove all elements from array
  this.splice(0, this.length);

  this.active = 0;
};

type AnyFunction = (...params:any[]) => any; // eslint-disable-line

/**
 * error callback to use by default
 */
function defaultErrorCallback(deferred: XMLHttpRequest, status: string): void {
  // do not display error message if request was aborted
  if (status === 'abort' || !deferred || deferred.status === 0) {
    return;
  }

  if (typeof Piwik_Popover === 'undefined') {
    console.log(`Request failed: ${deferred.responseText}`); // mostly for tests
    return;
  }

  if (Piwik_Popover.isOpen() && deferred && deferred.status === 500) {
    $(document.body).html(piwikHelper.escape(deferred.responseText));
  } else {
    $('#loadingError').show();
  }
}

function hasExplicitSegmentParam(params: QueryParameters): boolean {
  return Object.prototype.hasOwnProperty.call(params, 'segment')
    && typeof params.segment !== 'undefined';
}

export class ApiResponseError extends Error {}

class ChunkedBulkRequestError extends Error {
  xhr: jqXHR;

  status: string;

  errorThrown: unknown;

  constructor(xhr: jqXHR, status: string, errorThrown: unknown) {
    super('Chunked bulk request failed.');
    this.xhr = xhr;
    this.status = status;
    this.errorThrown = errorThrown;
  }
}

class ChunkedBulkAbortError extends Error {
  constructor() {
    super('Chunked bulk request was aborted.');
  }
}

class ChunkedBulkSessionTimeoutError extends Error {
  constructor() {
    super('Chunked bulk request timed out due to session expiration.');
  }
}

/**
 * Global ajax helper to handle requests within Matomo
 */
export default class AjaxHelper<T = any> { // eslint-disable-line
  private static readonly UNSUPPORTED_BULK_RESPONSE_OBJECT_ERROR = 'AjaxHelper returnResponseObject is not supported for bulk requests.';

  /**
   * Format of response
   */
  format = 'json';

  /**
   * A timeout for the request which will override any global timeout
   */
  timeout: number|null = null;

  /**
   * Callback function to be executed on success
   */
  callback: AnyFunction|null = null;

  /**
   * Use this.callback if an error is returned
   */
  useRegularCallbackInCaseOfError = false;

  /**
   * Callback function to be executed on error
   *
   * @deprecated use the jquery promise API
   */
  errorCallback: AnyFunction|null;

  withToken = false;

  /**
   * Callback function to be executed on complete (after error or success)
   *
   * @deprecated use the jquery promise API
   */
  completeCallback?: AnyFunction;

  /**
   * Params to be passed as GET params
   * @see ajaxHelper.mixinDefaultGetParams
   */
  getParams: QueryParameters = {};

  /**
   * Base URL used in the AJAX request. Can be set by setUrl.
   *
   * It is set to '?' rather than 'index.php?' to increase chances that it works
   * including for users who have an automatic 301 redirection from index.php? to ?
   * POST values are missing when there is such 301 redirection. So by by-passing
   * this 301 redirection, we avoid this issue.
   *
   * @see ajaxHelper.setUrl
   */
  getUrl = '?';

  /**
   * Params to be passed as GET params
   * @see ajaxHelper.mixinDefaultPostParams
   */
  postParams: QueryParameters = {};

  /**
   * Element to be displayed while loading
   */
  loadingElement: HTMLElement|null|JQuery|string = null;

  /**
   * Element to be displayed on error
   */
  errorElement: HTMLElement|JQuery|string = '#ajaxError';

  /**
   * Extra headers to add to the request.
   */
  headers?: Record<string, string> = {
    'X-Requested-With': 'XMLHttpRequest',
  };

  /**
   * Handle for current request
   */
  requestHandle: JQuery.jqXHR|null = null;

  abortController: AbortController|null = null;

  abortable = true;

  defaultParams = ['idSite', 'period', 'date', 'segment', 'language'];

  resolveWithHelper = false;

  // helper method entry point
  static fetch<R = any>( // eslint-disable-line
    params: QueryParameters|QueryParameters[],
    options: AjaxOptions = {},
  ): Promise<R> {
    if (Array.isArray(params)) {
      if (options.returnResponseObject) {
        throw new Error(this.UNSUPPORTED_BULK_RESPONSE_OBJECT_ERROR);
      }
    }

    const helper = new AjaxHelper<R>();
    if (options.withTokenInUrl) {
      helper.withTokenInUrl();
    }
    if (options.errorElement) {
      helper.setErrorElement(options.errorElement);
    }
    if (options.redirectOnSuccess) {
      helper.redirectOnSuccess(
        options.redirectOnSuccess !== true ? options.redirectOnSuccess : undefined,
      );
    }
    helper.setFormat(options.format || 'json');
    if (Array.isArray(params)) {
      helper.setBulkRequests(...(params as QueryParameters[]));
    } else {
      Object.keys(params).forEach((key) => {
        if (/password/i.test(key)) {
          throw new Error(`Password parameters are not allowed to be sent as GET parameter. Please send ${key} as POST parameter instead.`);
        }
      });

      /*
       * ajax helper does not encode the segment parameter assuming it is already encoded. this is
       * probably for pre-angularjs code, so we don't want to do this now, but just treat segment
       * as a normal query parameter input (so it will have double encoded values in input params
       * object, then naturally triple encoded in the URL after a $.param call), however we need
       * to support any existing uses of the old code, so instead we do a manual encode here. new
       * code that uses .fetch() will not need to pre-encode the parameter, while old code
       * can pre-encode it.
       *
       * If a segment value is explicitly provided, then that is added to the request params.
       * otherwise the request will use the segment value present in the current URL, if
       * available.
       */
      const hasExplicitSegment = hasExplicitSegmentParam(params);

      let segmentParam = {};
      if (hasExplicitSegment) {
        let segmentVal : string|null = null;
        if (params.segment !== null) {
          segmentVal = encodeURIComponent(params.segment as string);
        }
        segmentParam = {
          segment: segmentVal,
        };
      }

      helper.addParams({
        module: 'API',
        format: options.format || 'json',
        ...params,
        ...segmentParam,
      }, 'get');
    }
    if (options.postParams) {
      helper.addParams(options.postParams, 'post');
    }
    if (options.headers) {
      helper.headers = { ...helper.headers, ...options.headers };
    }

    let createErrorNotification = true;
    if (typeof options.createErrorNotification !== 'undefined'
      && !options.createErrorNotification
    ) {
      helper.useCallbackInCaseOfError();
      helper.setErrorCallback(null);
      createErrorNotification = false;
    }

    if (options.abortController) {
      helper.abortController = options.abortController;
    }

    if (options.returnResponseObject) {
      helper.resolveWithHelper = true;
    }

    if (options.abortable === false) {
      helper.abortable = false;
    }

    return helper.send().then((result: R | ErrorResponse | AjaxHelper) => {
      const data = result instanceof AjaxHelper ? result.requestHandle!.responseJSON : result;

      // check for error if not using default notification behavior
      const results = helper.postParams.method === 'API.getBulkRequest' && Array.isArray(data) ? data : [data];
      const errors = results.filter((r) => r.result === 'error').map((r) => r.message as string);

      if (errors.length) {
        throw new ApiResponseError(errors.filter((e) => e.length).join('\n'));
      }

      return result as R;
    }).catch((error: unknown) => {
      if (createErrorNotification || error instanceof ApiResponseError) {
        throw error;
      }

      let message = 'Something went wrong';
      if (error instanceof ChunkedBulkAbortError) {
        message = 'Request was possibly aborted';
      }
      if (error instanceof ChunkedBulkSessionTimeoutError) {
        message = 'Session timed out';
      }

      const status = typeof error === 'object' && error !== null && 'status' in error
        ? (error as jqXHR).status
        : null;
      if (status === 504) {
        message = 'Request was possibly aborted';
      }
      if (status === 429) {
        message = 'Rate Limit was exceed';
      }
      throw new Error(message);
    });
  }

  private static getBulkRequestLimit(): number {
    const bulkRequestLimit = parseInt(`${Matomo.apiBulkRequestLimit}`, 10);
    if (Number.isNaN(bulkRequestLimit)) {
      return -1;
    }

    return bulkRequestLimit;
  }

  private static splitIntoChunks<ElementType>(
    elements: ElementType[],
    chunkSize: number,
  ): ElementType[][] {
    const chunks: ElementType[][] = [];

    for (let i = 0; i < elements.length; i += chunkSize) {
      chunks.push(elements.slice(i, i + chunkSize));
    }

    return chunks;
  }

  private hideLoadingElement(): void {
    if (this.loadingElement) {
      $(this.loadingElement).hide();
    }
  }

  /**
   * Returns the API error a request failed with, eg an exception answered with a 4xx status, so it
   * is handled like one answered with status 200. A custom error callback set without
   * useCallbackInCaseOfError() keeps receiving it instead.
   */
  private getApiErrorResponse(xhr: jqXHR|null|undefined): ErrorResponse|null {
    const hasCustomErrorCallback = this.errorCallback !== null
      && this.errorCallback !== defaultErrorCallback
      && !this.useRegularCallbackInCaseOfError;

    if (hasCustomErrorCallback || !xhr) {
      return null;
    }

    if (xhr.status < 400 || xhr.status >= 500 || xhr.status === 429) {
      return null;
    }

    if (xhr.getResponseHeader('X-Matomo-Session-Timed-Out') === '1') {
      return null;
    }

    const response = xhr.responseJSON as ErrorResponse|undefined;
    if (!response || response.result !== 'error' || typeof response.message !== 'string') {
      return null;
    }

    return response;
  }

  private handleApiErrorResponseOrCallback(
    response: any, // eslint-disable-line @typescript-eslint/no-explicit-any
    status: string,
    request: jqXHR,
  ): void {
    this.hideLoadingElement();

    const results = this.postParams.method === 'API.getBulkRequest' && Array.isArray(response) ? response : [response];
    const errors = results.filter((r) => r.result === 'error')
      .map((r) => r.message as string)
      .filter((e) => e.length)
      // count occurrences of error messages
      .reduce((acc: Record<string, number>, e: string) => {
        acc[e] = (acc[e] || 0) + 1;
        return acc;
      }, {});

    if (errors && Object.keys(errors).length && !this.useRegularCallbackInCaseOfError) {
      let errorMessage = '';
      Object.keys(errors).forEach((error) => {
        if (errorMessage.length) {
          errorMessage += '<br />';
        }
        // append error count if it occurred more than once
        if (errors[error] > 1) {
          errorMessage += `${error} (${errors[error]}x)`;
        } else {
          errorMessage += error;
        }
      });
      let placeAt = null;
      let type: string|null = 'toast';
      if ($(this.errorElement).length && errorMessage.length) {
        $(this.errorElement).show();
        placeAt = this.errorElement;
        type = null;
      }

      const isLoggedIn = !document.querySelector('#login_form');
      if (errorMessage && isLoggedIn) {
        const UI = window['require']('piwik/UI'); // eslint-disable-line
        const notification = new UI.Notification();
        notification.show(errorMessage, {
          placeat: placeAt,
          context: 'error',
          type,
          id: 'ajaxHelper',
        });
        notification.scrollToNotification();
      }
    } else if (this.callback) {
      this.callback(response, status, request);
    }
  }

  private buildRequestUrl(getParameters: QueryParameters): string {
    const parameters = this.mixinDefaultGetParams(getParameters);

    let url = this.getUrl;
    if (url[url.length - 1] !== '?') {
      url += '&';
    }

    if (Object.prototype.hasOwnProperty.call(parameters, 'segment')) {
      const segmentValue = parameters.segment;
      delete parameters.segment;

      if (segmentValue !== null && typeof segmentValue !== 'undefined') {
        // We can't run the segment through a full encode helper here, as legacy callers may
        // already pass a pre-encoded value and we would double-encode it. So we manually escape
        // the few characters that carry query-string meaning to keep the value a single
        // parameter. A correctly encoded segment never contains these literally, so this leaves
        // already-encoded values untouched.
        const safeSegmentValue = `${segmentValue}`
          .replace(/&/g, '%26')
          .replace(/#/g, '%23')
          .replace(/\?/g, '%3F');
        url = `${url}segment=${safeSegmentValue}&`;
      }
    }
    if (parameters.date) {
      const dateStr = parameters.date.toString();
      const period = parameters.period as string|undefined;

      // Bound the date string to the character set Matomo date syntax uses.
      // This runs unconditionally, so even requests without a recognized period can't
      // push unexpected characters into the query string.
      if (!/^[a-z0-9, -]+$/i.test(dateStr)) {
        throw new Error(`Invalid date '${dateStr}'.`);
      }

      // Reject date values that don't match the selected period. Skip when no period is present
      // (some API requests omit it) and skip unrecognized periods so we don't reject periods the
      // backend supports but the frontend doesn't register.
      if (period && Periods.isRecognizedPeriod(period)) {
        // only the numeric lastN/previousN and comma-range forms are multiple-period requests.
        const isMultiplePeriod = /^(last|previous)\d/i.test(dateStr) || dateStr.indexOf(',') !== -1;

        try {
          if (isMultiplePeriod && period !== 'range') {
            Range.parse(dateStr, period);
          } else {
            Periods.parse(period, dateStr);
          }
        } catch (e) {
          throw new Error(`Invalid date '${dateStr}' for period '${period}'.`);
        }
      }

      url = `${url}date=${encodeURIComponent(dateStr).replace(/%2C/g, ',')}&`;
      delete parameters.date;
    }
    url += $.param(parameters);

    return url;
  }

  private buildChunkedBulkAjaxCall(urls: Array<string|QueryParameters>): JQuery.jqXHR {
    const url = this.buildRequestUrl({ ...this.getParams });

    const urlsProcessed = urls.map((bulkUrl) => (typeof bulkUrl === 'string' ? bulkUrl : $.param(bulkUrl)));

    return $.ajax({
      type: 'POST',
      async: true,
      url,
      dataType: this.format || 'json',
      headers: this.headers ? this.headers : undefined,
      data: this.mixinDefaultPostParams({
        ...this.postParams,
        urls: urlsProcessed,
      }),
      timeout: this.timeout !== null ? this.timeout : undefined,
    });
  }

  private getBulkRequestUrls(): Array<string|QueryParameters>|null {
    if (this.postParams.method !== 'API.getBulkRequest' || !Array.isArray(this.postParams.urls)) {
      return null;
    }

    return this.postParams.urls as Array<string|QueryParameters>;
  }

  private shouldSendBulkRequestInChunks(): boolean {
    const bulkRequestUrls = this.getBulkRequestUrls();
    if (!bulkRequestUrls) {
      return false;
    }

    const bulkRequestLimit = AjaxHelper.getBulkRequestLimit();
    return bulkRequestLimit > 0 && bulkRequestUrls.length > bulkRequestLimit;
  }

  private shouldRejectBulkResponseObjectRequest(): boolean {
    return !!this.getBulkRequestUrls() && this.resolveWithHelper;
  }

  private sendBulkRequestInChunks(): Promise<T | ErrorResponse> {
    const bulkRequestUrls = this.getBulkRequestUrls();
    if (!bulkRequestUrls) {
      return Promise.resolve([] as unknown as (T | ErrorResponse));
    }

    const bulkRequestLimit = AjaxHelper.getBulkRequestLimit();
    if (bulkRequestLimit <= 0) {
      return Promise.resolve([] as unknown as (T | ErrorResponse));
    }

    // Validate before queueing so invalid requests reject without consuming a queue slot.
    try {
      this.buildRequestUrl({ ...this.getParams });
    } catch (e) {
      this.hideLoadingElement();
      return Promise.reject(e);
    }

    const chunkedAbortController = this.abortController || new AbortController();
    this.abortController = chunkedAbortController;

    let activeChunkRequest: jqXHR|null = null;
    let isQueueFinalized = false;
    let hasCompleteCallbackRun = false;

    const finalizeQueue = () => {
      if (isQueueFinalized || !this.abortable) {
        return;
      }

      window.globalAjaxQueue.active -= 1;
      isQueueFinalized = true;
    };

    const runCompleteCallback = (request: jqXHR, status: string) => {
      if (hasCompleteCallbackRun || !this.completeCallback) {
        return;
      }

      hasCompleteCallbackRun = true;
      this.completeCallback(request, status);
    };

    const requestHandle = {
      readyState: 1,
      status: 0,
      statusText: '',
      responseJSON: [] as unknown[],
      abort: () => {
        chunkedAbortController.abort();
      },
    };
    const requestHandleAsJqXHR = requestHandle as unknown as jqXHR;
    let callbackRequest = requestHandleAsJqXHR;
    this.requestHandle = requestHandleAsJqXHR;

    if (this.abortable) {
      window.globalAjaxQueue.push(requestHandleAsJqXHR as unknown as XMLHttpRequest);
    }

    chunkedAbortController.signal.addEventListener('abort', () => {
      if (activeChunkRequest) {
        activeChunkRequest.abort();
      }
    });

    const chunks = AjaxHelper.splitIntoChunks(bulkRequestUrls, bulkRequestLimit);
    const results: unknown[] = [];

    const sendChunk = (chunkIndex: number): Promise<unknown[]> => {
      if (chunkIndex >= chunks.length) {
        return Promise.resolve(results);
      }

      activeChunkRequest = this.buildChunkedBulkAjaxCall(chunks[chunkIndex]);

      return new Promise<unknown[]>((resolve, reject) => {
        activeChunkRequest!.then((chunkResult: unknown, status: string, xhr: jqXHR) => {
          callbackRequest = xhr;
          requestHandle.readyState = xhr.readyState;
          requestHandle.status = xhr.status;
          requestHandle.statusText = xhr.statusText || status;

          if (Array.isArray(chunkResult)) {
            results.push(...chunkResult);
          } else {
            results.push(chunkResult);
          }

          resolve(results);
        }).fail((xhr: jqXHR, status: string, errorThrown: unknown) => {
          requestHandle.readyState = xhr.readyState;
          requestHandle.status = xhr.status;
          requestHandle.statusText = xhr.statusText || status;
          reject(new ChunkedBulkRequestError(xhr, status, errorThrown));
        });
      }).then(() => sendChunk(chunkIndex + 1));
    };

    return sendChunk(0).then((chunkResults) => {
      requestHandle.readyState = 4;
      requestHandle.responseJSON = chunkResults;

      this.handleApiErrorResponseOrCallback(chunkResults, 'success', callbackRequest);

      finalizeQueue();
      runCompleteCallback(callbackRequest, 'success');

      if (Matomo.ajaxRequestFinished) {
        Matomo.ajaxRequestFinished();
      }

      return chunkResults as unknown as (T | ErrorResponse);
    }).catch((error: unknown) => {
      if (!(error instanceof ChunkedBulkRequestError)) {
        throw error;
      }

      const { xhr, status, errorThrown } = error;

      finalizeQueue();

      if (this.errorCallback) {
        this.errorCallback.apply(this, [xhr, status, errorThrown]);
      }

      runCompleteCallback(xhr, status);

      if (xhr.status === 429) {
        console.log(`Warning: the '${$.param(this.getParams)}' request was rate limited!`);
        throw xhr;
      }

      if (xhr.statusText === 'abort' || xhr.status === 0) {
        throw new ChunkedBulkAbortError();
      }

      const isInApp = !document.querySelector('#login_form');
      const sessionTimedOut = xhr.getResponseHeader('X-Matomo-Session-Timed-Out') === '1';

      if (sessionTimedOut && isInApp) {
        setCookie('matomo_session_timed_out', '1', 60 * 1000);
        Matomo.helper.refreshAfter(0);
        throw new ChunkedBulkSessionTimeoutError();
      }

      console.log(`Warning: the ${$.param(this.getParams)} request failed!`);

      throw xhr;
    });
  }

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  static post<R = any>(
    params: QueryParameters,
    // eslint-disable-next-line
    postParams: any = {},
    options: AjaxOptions = {},
  ): Promise<R> {
    return AjaxHelper.fetch<R>(params, { ...options, postParams });
  }

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  static oneAtATime<R = any>(
    method: string,
    options?: AjaxOptions,
  ): (params: QueryParameters, postParams?: QueryParameters) => Promise<R> {
    let abortController: AbortController|null = null;

    return (params: QueryParameters, postParams?: QueryParameters) => {
      if (abortController) {
        abortController.abort();
      }

      abortController = new AbortController();
      return AjaxHelper.post<R>(
        {
          ...params,
          method,
        },
        postParams,
        {
          ...options,
          abortController,
        },
      ).finally(() => {
        abortController = null;
      });
    };
  }

  constructor() {
    this.errorCallback = defaultErrorCallback;
  }

  /**
   * Adds params to the request.
   * If params are given more then once, the latest given value is used for the request
   *
   * @param  initialParams
   * @param  type  type of given parameters (POST or GET)
   * @return {void}
   */
  addParams(initialParams: QueryParameters|string, type: string): void {
    const params: QueryParameters = typeof initialParams === 'string'
      ? window.broadcast.getValuesFromUrl(initialParams) : initialParams;

    const arrayParams = ['compareSegments', 'comparePeriods', 'compareDates'];
    Object.keys(params).forEach((key) => {
      // String input is validated after serialization.
      if (!isCanonicalQueryParameterName(key)) {
        reportUnsupportedQueryParameterName(key);
        return;
      }

      let value = params[key];
      if (arrayParams.indexOf(key) !== -1
        && !value
      ) {
        return;
      }

      if (typeof value === 'boolean') {
        value = value ? 1 : 0;
      }

      if (type.toLowerCase() === 'get') {
        this.getParams[key] = value;
      } else if (type.toLowerCase() === 'post') {
        this.postParams[key] = value;
      }
    });
  }

  withTokenInUrl(): void {
    this.withToken = true;
  }

  /**
   * Sets the base URL to use in the AJAX request.
   */
  setUrl(url: string): void {
    this.addParams(broadcast.getValuesFromUrl(url), 'GET');
  }

  /**
   * Gets this helper instance ready to send a bulk request. Each argument to this
   * function is a single request to use.
   */
  setBulkRequests(...urls: Array<string|QueryParameters>): void {
    const urlsProcessed = urls.map((u) => (typeof u === 'string' ? u : $.param(u)));

    this.addParams({
      module: 'API',
      method: 'API.getBulkRequest',
      urls: urlsProcessed,
      format: 'json',
    }, 'post');
  }

  /**
   * Set a timeout (in milliseconds) for the request. This will override any global timeout.
   *
   * @param timeout  Timeout in milliseconds
   */
  setTimeout(timeout: number): void {
    this.timeout = timeout;
  }

  /**
   * Sets the callback called after the request finishes
   *
   * @param callback  Callback function
   * @deprecated use the jquery promise API
   */
  setCallback(callback: AnyFunction): void {
    this.callback = callback;
  }

  /**
   * Set that the callback passed to setCallback() should be used if an application error (i.e. an
   * Exception in PHP) is returned.
   */
  useCallbackInCaseOfError(): void {
    this.useRegularCallbackInCaseOfError = true;
  }

  /**
   * Set callback to redirect on success handler
   * &update=1(+x) will be appended to the current url
   *
   * @param [params] to modify in redirect url
   * @return {void}
   */
  redirectOnSuccess(params?: QueryParameters): void {
    this.setCallback(() => {
      piwikHelper.redirect(params);
    });
  }

  /**
   * Sets the callback called in case of an error within the request
   *
   * @deprecated use the jquery promise API
   */
  setErrorCallback(callback: AnyFunction|null): void {
    this.errorCallback = callback;
  }

  /**
   * Sets the complete callback which is called after an error or success callback.
   *
   * @deprecated use the jquery promise API
   */
  setCompleteCallback(callback: AnyFunction): void {
    this.completeCallback = callback;
  }

  /**
   * Sets the response format for the request
   *
   * @param format  response format (e.g. json, html, ...)
   */
  setFormat(format: string): void {
    this.format = format;
  }

  /**
   * Set the div element to show while request is loading
   *
   * @param [element]  selector for the loading element
   */
  setLoadingElement(element: string|HTMLElement|JQuery): void {
    this.loadingElement = element || '#ajaxLoadingDiv';
  }

  /**
   * Set the div element to show on error
   *
   * @param element  selector for the error element
   */
  setErrorElement(element: HTMLElement|JQuery|string): void {
    if (!element) {
      return;
    }
    this.errorElement = element;
  }

  /**
   * Detect whether are allowed to use the given default parameter or not
   */
  private useGETDefaultParameter(parameter: string): boolean {
    if (parameter && this.defaultParams) {
      for (let i = 0; i < this.defaultParams.length; i += 1) {
        if (this.defaultParams[i] === parameter) {
          return true;
        }
      }
    }

    return false;
  }

  /**
   * Removes a default parameter that is usually send automatically along the request.
   *
   * @param parameter  A name such as "period", "date", "segment".
   */
  removeDefaultParameter(parameter: string): void {
    if (parameter && this.defaultParams) {
      for (let i = 0; i < this.defaultParams.length; i += 1) {
        if (this.defaultParams[i] === parameter) {
          this.defaultParams.splice(i, 1);
        }
      }
    }
  }

  /**
   * Send the request
   */
  send(): Promise<T | ErrorResponse> {
    if ($(this.errorElement).length) {
      $(this.errorElement).hide();
    }

    if (this.shouldRejectBulkResponseObjectRequest()) {
      throw new Error(AjaxHelper.UNSUPPORTED_BULK_RESPONSE_OBJECT_ERROR);
    }

    if (this.loadingElement) {
      $(this.loadingElement).fadeIn();
    }

    if (this.shouldSendBulkRequestInChunks()) {
      return this.sendBulkRequestInChunks();
    }

    try {
      this.requestHandle = this.buildAjaxCall();
    } catch (e) {
      this.hideLoadingElement();
      return Promise.reject(e);
    }
    if (this.abortable) {
      window.globalAjaxQueue.push(this.requestHandle);
    }

    if (this.abortController) {
      this.abortController.signal.addEventListener('abort', () => {
        if (this.requestHandle) {
          this.requestHandle.abort();
        }
      });
    }

    const result = new Promise<T | ErrorResponse>((resolve, reject) => {
      this.requestHandle!.then((data: unknown) => {
        if (this.resolveWithHelper) {
          // NOTE: we can't resolve w/ the jquery xhr, because it's a promise, and will
          // just result in following the promise chain back to 'data'
          resolve(this as unknown as (T | ErrorResponse)); // casting hack here
        } else {
          resolve(data as (T | ErrorResponse)); // ignoring textStatus/jqXHR
        }
      }).fail((xhr: jqXHR) => {
        if (xhr.status === 429) {
          console.log(`Warning: the '${$.param(this.getParams)}' request was rate limited!`);
          reject(xhr);
          return;
        }

        if (xhr.statusText === 'abort' || xhr.status === 0) {
          return;
        }

        const isInApp = !document.querySelector('#login_form');
        const sessionTimedOut = xhr.getResponseHeader('X-Matomo-Session-Timed-Out') === '1';

        if (sessionTimedOut && isInApp) {
          setCookie('matomo_session_timed_out', '1', 60 * 1000);
          Matomo.helper.refreshAfter(0);
          return;
        }

        const apiError = this.getApiErrorResponse(xhr);
        if (apiError) {
          resolve(this.resolveWithHelper ? this as unknown as (T | ErrorResponse) : apiError);
          return;
        }

        console.log(`Warning: the ${$.param(this.getParams)} request failed!`);

        reject(xhr);
      });
    });

    return result;
  }

  /**
   * Aborts the current request if it is (still) running
   */
  abort(): void {
    if (this.requestHandle && typeof this.requestHandle.abort === 'function') {
      this.requestHandle.abort();
      this.requestHandle = null;
    }
  }

  /**
   * Builds and sends the ajax requests
   */
  private buildAjaxCall(): JQuery.jqXHR {
    const self = this;
    const url = this.buildRequestUrl(this.getParams);

    const ajaxCall = {
      type: 'POST',
      async: true,
      url,
      dataType: this.format || 'json',
      complete: this.completeCallback,
      headers: this.headers ? this.headers : undefined,
      error: function errorCallback(...args: any[]) { // eslint-disable-line
        if (self.abortable) {
          window.globalAjaxQueue.active -= 1;
        }

        const apiError = self.getApiErrorResponse(args[0]);
        if (apiError) {
          self.handleApiErrorResponseOrCallback(apiError, args[1], args[0]);

          if (Matomo.ajaxRequestFinished) {
            Matomo.ajaxRequestFinished();
          }
          return;
        }

        if (self.errorCallback) {
          self.errorCallback.apply(this, args);
        }
      },
      success: (response: any, status: string, request: jqXHR) => { // eslint-disable-line
        this.handleApiErrorResponseOrCallback(response, status, request);

        if (self.abortable) {
          window.globalAjaxQueue.active -= 1;
        }
        if (Matomo.ajaxRequestFinished) {
          Matomo.ajaxRequestFinished();
        }
      },
      data: this.mixinDefaultPostParams(this.postParams),
      timeout: this.timeout !== null ? this.timeout : undefined,
    };

    return $.ajax(ajaxCall);
  }

  private isRequestToApiMethod() {
    return (this.getParams && this.getParams.module === 'API' && this.getParams.method)
      || (this.postParams && this.postParams.module === 'API' && this.postParams.method);
  }

  isWidgetizedRequest(): boolean {
    return (broadcast.getValueFromUrl('module') === 'Widgetize');
  }

  private getDefaultPostParams() {
    if (this.withToken || this.isRequestToApiMethod() || Matomo.shouldPropagateTokenAuth) {
      return {
        token_auth: Matomo.token_auth,
        // When viewing a widgetized report there won't be any session that can be used, so don't
        // force session usage
        force_api_session: broadcast.isWidgetizeRequestWithoutSession() ? 0 : 1,
      };
    }

    return {};
  }

  /**
   * Mixin the default parameters to send as POST
   *
   * @param params   parameter object
   */
  private mixinDefaultPostParams(params: QueryParameters): QueryParameters {
    const defaultParams = this.getDefaultPostParams();

    const mergedParams = {
      ...defaultParams,
      ...params,
    };

    return mergedParams;
  }

  /**
   * Mixin the default parameters to send as GET
   *
   * @param   params   parameter object
   */
  public mixinDefaultGetParams(originalParams: QueryParameters): QueryParameters {
    const segment = MatomoUrl.getSearchParam('segment');

    const defaultParams: Record<string, string> = {
      idSite: Matomo.idSite ? Matomo.idSite.toString() : broadcast.getValueFromUrl('idSite'),
      period: Matomo.period || broadcast.getValueFromUrl('period'),
      segment,
      // Widgets and the reporting menu are loaded by their own requests, which the page's
      // ?language= would otherwise not reach, leaving them in the user's stored language.
      language: MatomoUrl.getSearchParam('language'),
    };

    const params = originalParams;
    const hasExplicitSegment = hasExplicitSegmentParam(params)
      || hasExplicitSegmentParam(this.postParams);

    // never append token_auth to url
    if (params.token_auth) {
      params.token_auth = null;
      delete params.token_auth;
    }

    Object.keys(defaultParams).forEach((key) => {
      if (this.useGETDefaultParameter(key)
        && !(key === 'segment' && hasExplicitSegment)
        && (params[key] === null || typeof params[key] === 'undefined' || params[key] === '')
        && (this.postParams[key] === null
          || typeof this.postParams[key] === 'undefined'
          || this.postParams[key] === '')
        && defaultParams[key]
      ) {
        params[key] = defaultParams[key];
      }
    });

    // handle default date & period if not already set
    if (this.useGETDefaultParameter('date') && !params.date && !this.postParams.date) {
      params.date = Matomo.currentDateString;
    }

    return params;
  }

  getRequestHandle(): jqXHR|null {
    return this.requestHandle;
  }
}
