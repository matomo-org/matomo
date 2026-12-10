/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import jqXHR = JQuery.jqXHR;
import { ExtendedKeyboardEvent } from 'mousetrap';

declare global {
  import PlainObject = JQuery.PlainObject;
  type QueryParameterValue = string | number | null | undefined | QueryParameterValue[];
  type QueryParameters = Record<string, QueryParameterValue | QueryParameters>;

  class DataTable_RowAction {
    protected dataTable: any;
    public actionName: string;
    public trEventName: string;

    constructor(dataTable: any);

    openPopover(apiAction: string, idSubtable: string|number, extraParams: QueryParameters);
    trigger(tr: HTMLElement|JQuery, originalEvent: Event, subTableLabel: string);
    performAction(idSubtable: string|number, tr: HTMLElement|JQuery, originalEvent: Event);
    doOpenPopover(urlParam: string);
  }

  interface WrappedEventListener extends Function {
    wrapper?: (evt: Event) => void;
  }

  /**
   * global ajax queue
   *
   * @type {Array} array holding XhrRequests with automatic cleanup
   */
  interface GlobalAjaxQueue extends Array<XMLHttpRequest|null> {
    active:number;

    /**
     * Removes all finished requests from the queue.
     *
     * @return {void}
     */
    clean();

    /**
     * Extend Array.push with automatic cleanup for finished requests
     *
     * @return {Object}
     */
    push(...args: (XMLHttpRequest|jqXHR|null)[]);

    /**
     * Extend with abort function to abort all queued requests
     *
     * @return {void}
     */
    abort();
  }

  interface PiwikPopoverGlobal {
    isOpen();
    close();
    setTitle(title: string): void;
    setContent(html: string|HTMLElement|JQuery|JQLite): void;
    showError(title: string, message?: string, backLabel?: string): void;
    showLoading(loadingName: string, popoverSubject?: string, height?: number, dialogClass?: string): JQuery;
    onClose(fn: () => void);
    createPopupAndLoadUrl(url: string, loadingName: string, dialogClass?: string, ajaxRequest?: QueryParameters): void;
  }

  let Piwik_Popover: PiwikPopoverGlobal;

  type ModalConfirmCallbacks = Record<string, () => void>;

  interface ModalConfirmOptions {
    onCloseEnd?: () => void;
    fixedFooter?: boolean;
  }

  interface PiwikHelperGlobal {
    escape(text: string): string;
    addBreakpointsToUrl(url: string): string;
    redirect(params?: any);
    getCurrentQueryStringWithParametersModified(newparams: string);
    htmlDecode(encoded: string): string;
    htmlEntities(value: string): string;
    normalize(value: string): string;
    modalConfirm(element: JQuery|HTMLElement|string, callbacks?: ModalConfirmCallbacks, options?: ModalConfirmOptions);
    isReportingPage(): boolean;
    setMarginLeftToBeInViewport(elementToPosition: JQuery|Element|string): void;
    lazyScrollTo(element: JQuery|HTMLElement|string, time: number, forceScroll?: boolean): void;
    lazyScrollToContent(): void;
    registerShortcut(key: string, description: string, callback: (event: ExtendedKeyboardEvent) => void): void;
    compileVueEntryComponents(selector: JQuery|HTMLElement|string, extraProps?: Record<string, unknown>): void;
    destroyVueComponent(selector: JQuery|HTMLElement|string): void;
    compileVueDirectives(selector: JQuery|HTMLElement|string): void;
    calculateEvolution(currentValue: number, pastValue?: number|null): number;
    sendContentAsDownload(filename: string, content: any, mimeType?: string): void;
    showVisitorProfilePopup(visitorId: string, idSite: string|number): void;
    hideAjaxError(): void;
    showAjaxLoading(loadingDivID?: string): void;
    hideAjaxLoading(loadingDivID?: string): void;
    refreshAfter(timeoutPeriod: number): void;
  }

  let piwikHelper: PiwikHelperGlobal;

  interface BroadcastGlobal {
    getValueFromUrl(paramName: string, url?: string): string;
    getValuesFromUrl(paramName: string, decode?: boolean): QueryParameters;
    getValueFromHash(paramName: string, url?: string): string;
    isWidgetizeRequestWithoutSession(): boolean;
    updateParamValue(newParamValue: string, urlStr: string): string;
    propagateNewPage(str?: string, showAjaxLoading?: boolean, strHash?: string, paramsToRemove?: string[], wholeNewUrl?: string);
    propagateNewPopoverParameter(handleName: string, value?: string);
    buildReportingUrl(ajaxUrl: string): string;
    isLoginPage(): boolean;
    isNoDataPage(): boolean;
    resetPopoverStack(): void;
    addPopoverHandler(handlerName: string, callback: (string) => void): void;

    popoverHandlers: Record<string, (param: string) => void>;
  }

  let broadcast: BroadcastGlobal;

  interface ColorManagerService {
    getColor(namespace: string, name: string): string;
    getColors(namespace: string, names: string[], asArray?: boolean): string[]|{[name: string]: string};
  }

  interface SparklineColors extends Record<string, string> {
    lineColor: string[];
  }

  interface PiwikGlobal {
    installation: boolean; // only set while Matomo is installing
    timezoneOffset: number;
    addCustomPeriod: (name: string, periodClass: any) => void;
    shouldPropagateTokenAuth: boolean;
    token_auth: string;
    idSite: string|number;
    /**
     * @deprecated
     */
    siteName: string;
    currentSiteName: string;
    siteMainUrl?: string;
    period?: string;
    currentDateString?: string;
    startDateString?: string;
    endDateString?: string;
    userCapabilities: string[];
    piwik_url: string;
    helper: PiwikHelperGlobal;
    broadcast: BroadcastGlobal;
    ColorManager: ColorManagerService;
    ajaxRequestFinished?: () => void;
    minDateYear: number;
    minDateMonth: number;
    minDateDay: number;
    maxDateYear: number;
    maxDateMonth: number;
    maxDateDay: number;
    config: Record<string, string|number|string[]>;
    hasSuperUserAccess: boolean;
    language: string;
    cacheBuster: string;
    numbers: Record<string, any>;
    visitorProfileEnabled: boolean;
    visitorProfileAvailable: boolean;
    languageName: string;
    isPagesComparisonApiDisabled: boolean; // can be set to avoid checks on Api.getPagesComparisonsDisabledFor
    userLogin?: string;
    userCurrentRole: string;
    isUserAnonymous: boolean;
    userHasSomeAdminAccess: boolean;
    requiresPasswordConfirmation: boolean;
    disableTrackingMatomoAppLinks: boolean;
    apiBulkRequestLimit: number;
    /** Set by Transitions: whether the website in the URL has pre-processed pages. */
    transitionsHasPreprocessedPages?: boolean;

    visitorLogEnabled: boolean;
    visitorLogUnavailableSegments: string[];
    updatePeriodParamsFromUrl(): void;
    updateTitle(date: string, period: string, c: string, s: string, segment?: string): void;
    hasUserCapability(capability: string): boolean;
    getLoginModule(): string;
    getBaseDatePickerOptions(defaultDate?: Date|null): {[key: string]: any};
    getSparklineColors(): SparklineColors;
    getBaseDatePickerOptions(defaultDate: Date|null): any;
    getThemeMode(): string;
    setThemeMode(preferredThemeMode: string): void;

    on(eventName: string, listener: WrappedEventListener): void;
    off(eventName: string, listener: WrappedEventListener): void;
    postEvent(eventName: string, ...args: any[]): void;
    postEventNoEmit(eventName: string, ...args: any[]): void;
  }

  let piwik: PiwikGlobal;

  interface WidgetsHelper {
    availableWidgets?: unknown[];
    getAvailableWidgets(callback?: (widgets: Record<string, unknown[]>) => unknown);
    clearAvailableWidgets();
    getWidgetObjectFromUniqueId(id: string, callback: (widget: unknown) => void);

    firstGetAvailableWidgetsCall?: Promise<void>;
  }

  let widgetsHelper: WidgetsHelper;

  interface ListingFormatter {
    formatAnd(values: string[]): string;
    formatOr(values: string[]): string;
  }

  /** A detail row of one Transitions group, as returned by Transitions.getTransitionsForAction. */
  interface TransitionsDetailRow {
    label?: string;
    url?: string;
    referrals: number;
    percentage: number;
  }

  /** The legacy data layer: the API calls and the parsing into per-group totals. */
  interface TransitionsModel {
    [metric: string]: any;
    date: string;
    pageviews: number;
    loops: number;
    exits: number;
    directEntries: number;
    groupTitles: Record<string, string>;
    /** Per loaded part: whether stored data of a pre-processed page served it, and when it was built (UTC). */
    partSources: Partial<Record<
      'internalReferrers'|'followingActions'|'externalReferrers',
      { preprocessed: boolean; preprocessedAt: string }
    >>;
    loadData(
      actionType: string,
      actionName: string,
      overrideParams: Record<string, string>|null,
      callback: () => void,
    ): void;
    /** Loads one part of the report into the model; exits are derived once both page parts are in. */
    loadPart(
      part: 'internalReferrers'|'followingActions'|'externalReferrers',
      actionType: string,
      actionName: string,
      overrideParams: Record<string, string>|null,
      callback: () => void,
    ): void;
    getTotalNbPageviews(): number|false;
    /** Calls back with the site's total pageviews, now or once it arrives. `false` when there is none. */
    whenTotalNbPageviewsLoaded(callback: (nbPageviews: number|false) => void): void;
    /** Marks the fire-once total resolved and drains everything waiting on it. */
    notifyTotalNbPageviewsLoaded(nbPageviews: number|false): void;
    getGroupTitle(groupName: string): string;
    getDetailsForGroup(groupName: string): TransitionsDetailRow[];
    getPercentage(metric: string, formatted?: boolean): number|string;
  }

  interface TransitionsModelGlobal {
    new (ajax: TransitionsAjax): TransitionsModel;
  }

  interface TransitionsAjax {
    /** Aborts the report requests still in flight; the site total request is left to finish. */
    abort(): void;
    /** Diverts API errors to a callback, so a caller can display them itself. */
    setErrorCallback(
      callback: (errorName: string, params: Record<string, unknown>) => void,
    ): void;
  }

  interface TransitionsAjaxGlobal {
    new (): TransitionsAjax;
  }

  interface SegmentedVisitorLogService {
    show(apiMethod: string, segment: string, extraParams: Record<string|number, unknown>): void;
  }

  interface VisibilityGlobal {
    isSupported: () => boolean;
    hidden: () => boolean;
    change: (callback: (event?: Event, state?: unknown) => void) => number | null;
    unbind: (id: number) => void;
  }

  interface RowAction {
    name: string;
    dataTableIcon: string;
    order: number;
    dataTableIconTooltip?: string[];
    isAvailableOnReport(dataTableParams: QueryParameters, tr: HTMLElement|JQuery): boolean;
    isAvailableOnRow(dataTableParams: QueryParameters, tr: HTMLElement|JQuery): boolean;
    createInstance(dataTable: any, urlParam: string): DataTable_RowAction;
  }

  interface DataTableRowActionsRegisteryService {
    register(rowAction: RowAction);
  }

  // the jquery type defs have trouble with $(HTMLElement | string | ...), so adding an overload
  // specifically for that
  interface JQueryStaticResolve {
    (selector: HTMLElement | string | JQuery | PlainObject, context?: Element | Document | JQuery | JQuery.Selector): JQuery;
  }

  interface Window {
    // Report-parameter registries keyed by report type, populated by report plugins.
    resetReportParametersFunctions: Record<string, (report: any) => void>;
    updateReportParametersFunctions: Record<string, (report: any) => void>;
    getReportParametersFunctions: Record<string, (report: any) => unknown>;
    globalAjaxQueue: GlobalAjaxQueue;
    piwik: PiwikGlobal;
    piwikHelper: PiwikHelperGlobal;
    broadcast: BroadcastGlobal;
    hasBlockedContent: boolean;
    piwik_translations: {[key: string]: string};
    Materialize: M;
    widgetsHelper: WidgetsHelper;
    $: JQueryStatic & JQueryStaticResolve;
    Piwik_Popover: PiwikPopoverGlobal;
    ListingFormatter: ListingFormatter;
    Piwik_Transitions_Model: TransitionsModelGlobal;
    Piwik_Transitions_Ajax: TransitionsAjaxGlobal;
    SegmentedVisitorLog: SegmentedVisitorLogService;
    DataTable_RowActions_Registry: DataTableRowActionsRegisteryService;
    Visibility?: VisibilityGlobal;
    Cloud: any;

    _pk_translate(translationStringId: string, values: (string|number|boolean)[]): string;
    _pk_externalRawLink(url: string, values: (string|null)[]): string;
    require(p: string): any;
    initTopControls(): void;
    initializeSparklines(): void;
    // Accepts unknown to match the runtime implementation (DOMPurify tolerates non-string input),
    // so callers don't have to coerce possibly-undefined bindings before sanitizing.
    vueSanitize(content?: unknown): string;
    // Strict profile for content read back from `title` attributes, see the implementation.
    vueSanitizeTooltip(content?: unknown): string;
    vueSanitizeUrl(url: string): string;
    showEmptyDashboardNotification(): void;
  }
}

declare module '@vue/runtime-core' {
  export interface ComponentCustomProperties {
    // Value types mirror the translate() implementation, which accepts numbers/booleans (not just
    // strings), so callers don't have to String()-wrap numeric interpolation arguments.
    translate: (
      translationStringId: string,
      ...values: (string|string[]|number|number[]|boolean|boolean[])[]
    ) => string;
    translateOrDefault: (
      translationStringIdOrText: string,
      ...values: (string|string[]|number|number[]|boolean|boolean[])[]
    ) => string;
    $sanitize: Window['vueSanitize'];
    $sanitizeUrl: Window['vueSanitizeUrl'];
    externalLink: (url: string, ...values:string[]) => string;
    externalRawLink: (url: string, ...values:string[]) => string;
    formatNumber: (val: string|number, maxFractionDigits?: number, minFractionDigits?: number) => string;
    formatPercent: (val: string|number, maxFractionDigits?: number, minFractionDigits?: number) => string;
    formatCurrency: (val: string|number, cur: string, maxFractionDigits?: number, minFractionDigits?: number) => string;
    formatEvolution: (val: string|number, maxFractionDigits?: number, minFractionDigits?: number, noSign?: boolean) => string;
    calculateAndFormatEvolution: (valCur: string|number, valPrev: string|number, noSign?: boolean) => string;
  }
}
