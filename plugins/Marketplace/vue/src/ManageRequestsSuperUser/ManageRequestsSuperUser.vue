<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div class="manageRequestsSuperUser">
    <h2 class="manageRequestsSuperUser__title">{{ translate('Marketplace_ManageRequests') }}</h2>
    <p class="manageRequestsSuperUser__intro">{{ translate('Marketplace_ManageRequestsSuperUserIntro') }}</p>

    <div class="manageRequestsSuperUser__tabList" role="tablist">
      <!-- only the selected tab's panel is rendered, so only that tab names one it controls -->
      <button
        v-for="tab in tabs"
        :id="`manageRequestsTab-${tab.id}`"
        :key="tab.id"
        type="button"
        role="tab"
        class="manageRequestsSuperUser__tabItem"
        :class="{ 'manageRequestsSuperUser__tabItem--active': tab.id === activeTab }"
        :aria-selected="tab.id === activeTab ? 'true' : 'false'"
        :aria-controls="tab.id === activeTab ? `manageRequestsPanel-${tab.id}` : undefined"
        :tabindex="tab.id === activeTab ? 0 : -1"
        :data-tab="tab.id"
        @click="activeTab = tab.id"
        @keydown="onTabKeydown"
      >{{ tab.label }}</button>
    </div>

    <div
      v-if="activeTab === 'pending'"
      id="manageRequestsPanel-pending"
      class="manageRequestsSuperUser__panel manageRequestsSuperUser__pending"
      role="tabpanel"
      aria-labelledby="manageRequestsTab-pending"
    >
      <p v-if="pending.length === 0" class="manageRequestsSuperUser__empty">
        {{ translate('Marketplace_PendingRequestsEmpty') }}
      </p>

      <template v-else>
        <Alert v-if="showUserLimitBanner" severity="info" class="manageRequestsSuperUser__userLimit">
          <div
            class="manageRequestsSuperUser__userLimitText"
            v-html="$sanitize(translate(
              'Marketplace_ShopUserLimitExceeded',
              `<strong>${numUsers}</strong>`,
              `${shopUserLimit}`,
            ))"
          />
          <a
            class="manageRequestsSuperUser__userLimitContactSales"
            :href="contactSalesUrl"
            target="_blank"
            rel="noreferrer noopener"
          >{{ translate('Marketplace_ContactSales') }}</a>
        </Alert>

        <p v-if="hasPendingPaidPlugin" class="manageRequestsSuperUser__paidHint">
          {{ translate('Marketplace_PaidPluginRequestsApproveHint') }}
        </p>

        <div
          v-if="showInstallAllFree && canInstallFreePlugins && !showUserLimitBanner"
          class="manageRequestsSuperUser__toolbar"
        >
          <a
            class="btn btn-outline manageRequestsSuperUser__installAllFree"
            :class="{ disabled: isInstalling || busyPlugins.length > 0 }"
            :aria-disabled="isInstalling || busyPlugins.length > 0 ? 'true' : undefined"
            :href="installLink()"
            @click="onInstallClick($event, busyPlugins.length > 0)"
          >{{ translate('Marketplace_InstallAllFree') }}</a>
        </div>

        <div class="manageRequestsSuperUser__tableScroll">
          <table class="manageRequestsSuperUser__table manageRequestsSuperUser__table--pending">
            <colgroup>
              <col class="manageRequestsSuperUser__pluginColumn">
              <col class="manageRequestsSuperUser__numRequestsColumn">
              <col class="manageRequestsSuperUser__lastRequestedColumn">
              <col>
              <col class="manageRequestsSuperUser__actionColumn">
            </colgroup>
            <thead>
            <tr class="manageRequestsSuperUser__headRow">
              <SortableHeader
                v-for="column in pendingColumns"
                :key="column.id"
                class="manageRequestsSuperUser__headCell"
                :class="{ 'manageRequestsSuperUser__headCell--indented': column.id === 'displayName' }"
                :column="column.id"
                :label="column.label"
                :sort-column="sortColumn"
                :sort-order="sortOrder"
                @sort="sortPendingBy"
              />
              <th class="manageRequestsSuperUser__headCell">
                {{ translate('General_Action') }}
              </th>
            </tr>
            </thead>
            <tbody>
            <template v-for="plugin in sortedPending" :key="plugin.pluginName">
              <tr class="manageRequestsSuperUser__row" :data-plugin="plugin.pluginName">
                <td class="manageRequestsSuperUser__cell manageRequestsSuperUser__cell--flushStart">
                  <div class="manageRequestsSuperUser__pluginName">
                    <button
                      type="button"
                      class="manageRequestsSuperUser__toggle"
                      :aria-expanded="isExpanded(plugin) ? 'true' : 'false'"
                      :aria-controls="isExpanded(plugin) ? requesterPanelId(plugin) : undefined"
                      :aria-label="translate('Marketplace_ShowPluginRequesters', plugin.displayName)"
                      @click="toggleRequesters(plugin)"
                    >
                      <span
                        class="manageRequestsSuperUser__toggleIcon"
                        :class="isExpanded(plugin) ? 'icon-chevron-down' : 'icon-chevron-right'"
                        aria-hidden="true"
                      />
                    </button>
                    <a
                      class="manageRequestsSuperUser__pluginLink"
                      v-plugin-name="{ pluginName: plugin.pluginName }"
                    >{{ plugin.displayName }}</a>
                  </div>
                </td>
                <td class="manageRequestsSuperUser__cell manageRequestsSuperUser__numRequests">
                  {{ plugin.numRequests }}
                </td>
                <td class="manageRequestsSuperUser__cell manageRequestsSuperUser__date">
                  {{ plugin.lastRequestedAtPretty }}
                </td>
                <td class="manageRequestsSuperUser__cell manageRequestsSuperUser__price">
                  {{ priceLabel(plugin) }}
                </td>
                <td class="manageRequestsSuperUser__cell">
                  <div class="manageRequestsSuperUser__actionList">
                    <button
                      type="button"
                      class="manageRequestsSuperUser__decline"
                      :disabled="isBusy(plugin)"
                      @click="openDeclineDialog(plugin)"
                    >{{ translate('Marketplace_Decline') }}</button>
                    <a
                      v-if="plugin.isFree === true && plugin.canBeInstalled"
                      class="btn btn-outline manageRequestsSuperUser__approveAndInstall"
                      :class="{ disabled: isInstalling || isBusy(plugin) }"
                      :aria-disabled="isInstalling || isBusy(plugin) ? 'true' : undefined"
                      :href="installLink(plugin.pluginName)"
                      @click="onInstallClick($event, isBusy(plugin))"
                    >
                      <span class="manageRequestsSuperUser__actionText">
                        <span
                          v-for="(label, index) in actionLabels"
                          :key="index"
                          class="manageRequestsSuperUser__actionSizer"
                          :data-label="label"
                          aria-hidden="true"
                        />
                        <span class="manageRequestsSuperUser__actionLabel">{{ translate('Marketplace_ApproveAndInstall') }}</span>
                      </span>
                    </a>
                    <a
                      v-else-if="plugin.isFree === false && isOverShopUserLimit"
                      class="btn btn-outline manageRequestsSuperUser__contactSales"
                      :href="contactSalesUrl"
                      target="_blank"
                      rel="noreferrer noopener"
                    >
                      <span class="manageRequestsSuperUser__actionText">
                        <span
                          v-for="(label, index) in actionLabels"
                          :key="index"
                          class="manageRequestsSuperUser__actionSizer"
                          :data-label="label"
                          aria-hidden="true"
                        />
                        <span class="manageRequestsSuperUser__actionLabel">{{ translate('Marketplace_ContactSales') }}</span>
                      </span>
                    </a>
                    <a
                      v-else-if="plugin.isFree === false && plugin.cartUrl"
                      class="btn manageRequestsSuperUser__startTrial"
                      :class="{ disabled: isBusy(plugin) }"
                      :aria-disabled="isBusy(plugin) ? 'true' : undefined"
                      :href="$sanitizeUrl(plugin.cartUrl)"
                      target="_blank"
                      rel="noreferrer noopener"
                      @click="onTrialClick($event, isBusy(plugin))"
                    >
                      <span class="manageRequestsSuperUser__actionText">
                        <span
                          v-for="(label, index) in actionLabels"
                          :key="index"
                          class="manageRequestsSuperUser__actionSizer"
                          :data-label="label"
                          aria-hidden="true"
                        />
                        <span class="manageRequestsSuperUser__actionLabel">{{ translate(plugin.offersFreeTrial ? 'Marketplace_StartTrial30Days' : 'Marketplace_AddToCart') }}</span>
                      </span>
                    </a>
                  </div>
                </td>
              </tr>
              <tr
                v-if="isExpanded(plugin) || isClosing(plugin)"
                :id="requesterPanelId(plugin)"
                class="manageRequestsSuperUser__requesterPanel"
                :data-plugin="plugin.pluginName"
              >
                <td colspan="5" class="manageRequestsSuperUser__requesterPanelCell">
                  <Transition
                    appear
                    enter-from-class="manageRequestsSuperUser__requesterReveal--collapsed"
                    enter-active-class="manageRequestsSuperUser__requesterReveal--sliding"
                    leave-active-class="manageRequestsSuperUser__requesterReveal--sliding"
                    leave-to-class="manageRequestsSuperUser__requesterReveal--collapsed"
                    @after-leave="onRequestersClosed(plugin)"
                  >
                    <div v-if="isExpanded(plugin)" class="manageRequestsSuperUser__requesterReveal">
                      <div class="manageRequestsSuperUser__requesterRevealContent">
                        <table class="manageRequestsSuperUser__requesterTable">
                          <colgroup>
                            <col class="manageRequestsSuperUser__pluginColumn">
                            <col class="manageRequestsSuperUser__requestedOnColumn">
                            <col>
                          </colgroup>
                          <thead>
                          <tr class="manageRequestsSuperUser__requesterHeadRow">
                            <th class="manageRequestsSuperUser__requesterHeadCell">
                              {{ translate('Marketplace_RequestedBy') }}
                            </th>
                            <th class="manageRequestsSuperUser__requesterHeadCell">
                              {{ translate('Marketplace_RequestedOn') }}
                            </th>
                            <th class="manageRequestsSuperUser__requesterHeadCell">
                              {{ translate('General_Note') }}
                            </th>
                          </tr>
                          </thead>
                          <tbody>
                          <tr
                            v-for="(requester, index) in plugin.requesters"
                            :key="index"
                            class="manageRequestsSuperUser__requesterRow"
                          >
                            <td class="manageRequestsSuperUser__requesterCell">
                              <span>{{ requester.login || translate('General_Unknown') }}</span>
                              <span
                                v-if="requester.email"
                                class="manageRequestsSuperUser__email"
                              >{{ requester.email }}</span>
                            </td>
                            <td class="manageRequestsSuperUser__requesterCell manageRequestsSuperUser__date">
                              {{ requester.requestedAtPretty }}
                            </td>
                            <td class="manageRequestsSuperUser__requesterCell">
                              <span class="manageRequestsSuperUser__requesterNote">{{
                                requester.message || '-'
                              }}</span>
                            </td>
                          </tr>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </Transition>
                </td>
              </tr>
            </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>

    <div
      v-else
      id="manageRequestsPanel-history"
      class="manageRequestsSuperUser__panel manageRequestsSuperUser__history"
      role="tabpanel"
      aria-labelledby="manageRequestsTab-history"
    >
      <p v-if="decisions.length === 0" class="manageRequestsSuperUser__empty">
        {{ translate('Marketplace_NoPluginRequestDecisions') }}
      </p>

      <template v-else>
        <div class="manageRequestsSuperUser__tableScroll">
          <table class="manageRequestsSuperUser__table manageRequestsSuperUser__table--history">
            <colgroup>
              <col class="manageRequestsSuperUser__pluginColumn">
              <col class="manageRequestsSuperUser__numRequestsColumn">
              <col class="manageRequestsSuperUser__decisionColumn">
              <col class="manageRequestsSuperUser__decidedByColumn">
              <col>
              <col class="manageRequestsSuperUser__decidedAtColumn">
            </colgroup>
            <thead>
            <tr class="manageRequestsSuperUser__headRow">
              <template v-for="column in historyColumns" :key="column.id || column.label">
                <SortableHeader
                  v-if="column.id"
                  class="manageRequestsSuperUser__headCell"
                  :column="column.id"
                  :label="column.label"
                  :sort-column="historySortColumn"
                  :sort-order="historySortOrder"
                  @sort="sortHistoryBy"
                />
                <th v-else class="manageRequestsSuperUser__headCell">{{ column.label }}</th>
              </template>
            </tr>
            </thead>
            <tbody>
            <tr
              v-for="(decision, index) in sortedHistory"
              :key="`${decision.pluginName}-${decision.decidedAt}-${index}`"
              class="manageRequestsSuperUser__decision"
              :data-plugin="decision.pluginName"
            >
              <td class="manageRequestsSuperUser__cell">{{ decision.displayName }}</td>
              <td class="manageRequestsSuperUser__cell">{{ decision.numRequests }}</td>
              <td class="manageRequestsSuperUser__cell">
                <span
                  class="manageRequestsSuperUser__status"
                  :class="`manageRequestsSuperUser__status--${decision.decision}`"
                >{{ decisionLabel(decision.decision) }}</span>
              </td>
              <td class="manageRequestsSuperUser__cell">{{ decision.decidedBy || '-' }}</td>
              <td class="manageRequestsSuperUser__cell">
                <span
                  class="manageRequestsSuperUser__note"
                  :title="decision.note || undefined"
                >{{ decision.note || '-' }}</span>
              </td>
              <td class="manageRequestsSuperUser__cell manageRequestsSuperUser__date">
                {{ decision.decidedAtPretty }}
              </td>
            </tr>
            </tbody>
          </table>
        </div>
      </template>
    </div>

    <PluginRequestModal
      class="manageRequestsSuperUser__declineDialog"
      ref="declineDialog"
      :title="translate('Marketplace_DeclineRequestTitle')"
      :intro="declineText"
      :label="translate('Marketplace_MessageToRequesters')"
      input-id="declineRequestNote"
      :placeholder="translate('Marketplace_MessageToRequestersPlaceholder')"
      :invalid="isDeclineNoteTooLong"
      error-id="declineRequestNoteError"
      :error-message="isDeclineNoteTooLong
        ? translate('Marketplace_PluginRequestNoteTooLong', `${declineNoteLength}`, `${maxNoteLength}`)
        : ''"
      :submit-label="translate('Marketplace_DeclineRequest')"
      v-model="declineNote"
    />
  </div>
</template>

<script lang="ts">
import { ComponentPublicInstance, defineComponent, PropType } from 'vue';
import {
  AjaxHelper,
  ApiResponseError,
  Alert,
  Matomo,
  MatomoUrl,
  NotificationsStore,
  externalRawLink,
  translate,
} from 'CoreHome';
import { PluginName } from 'CorePluginsAdmin';
import { IPluginShopVariation } from '../types';
import {
  PERIOD_MONTHLY,
  ShopPeriod,
  formatAmount,
  monthlyAmount,
  toShopPeriod,
  variationPrice,
} from '../PluginDetails/shopPricing';
import PluginRequestModal from '../PluginRequestModal/PluginRequestModal.vue';
import SortableHeader from '../SortableHeader/SortableHeader.vue';
import { nextSortOrder, SortOrder } from '../SortableHeader/sortOrder';
import { MAX_NOTE_LENGTH, noteLength } from '../RequestTrial/noteLength';

export interface PluginRequester {
  login: string | null; // null for a deleted user
  email: string | null;
  requestedAt: string;
  requestedAtPretty: string;
  message: string | null;
}

export interface PendingPluginRequest {
  pluginName: string;
  displayName: string;
  isFree: boolean | null; // null when the Marketplace cannot be reached
  canBeInstalled: boolean;
  priceFrom: IPluginShopVariation | null;
  cartUrl: string | null;
  offersFreeTrial: boolean;
  requestType: 'trial' | 'install';
  numRequests: number;
  lastRequestedAt: string;
  lastRequestedAtPretty: string;
  requesters: PluginRequester[];
}

export interface PluginRequestDecision {
  pluginName: string;
  displayName: string;
  numRequests: number;
  decision: 'approved' | 'declined';
  decidedBy: string | null; // null for an automatic decision, or a deleted user
  note: string | null;
  decidedAt: string;
  decidedAtPretty: string;
}

type Tab = 'pending' | 'history';

type PendingSortColumn = 'displayName' | 'numRequests' | 'lastRequestedAt' | 'price';

type HistorySortColumn = 'displayName' | 'numRequests' | 'decision' | 'decidedBy' | 'decidedAt';

const FIRST_SORT_ORDER: Record<PendingSortColumn, SortOrder> = {
  displayName: 'asc',
  numRequests: 'desc',
  lastRequestedAt: 'desc',
  price: 'asc',
};

const FIRST_HISTORY_SORT_ORDER: Record<HistorySortColumn, SortOrder> = {
  displayName: 'asc',
  numRequests: 'desc',
  decision: 'asc',
  decidedBy: 'asc',
  decidedAt: 'desc',
};

interface ShownPrice {
  variation: IPluginShopVariation;
  price: number;
  period: ShopPeriod;
  currency: string;
}

/**
 * Null when the price is unknown, which the table shows as '-' and the price sort puts last
 */
function shownPrice(plugin: PendingPluginRequest): ShownPrice | null {
  const variation = plugin.priceFrom;
  const price = variationPrice(variation || undefined);
  const period = toShopPeriod(variation?.period || '');
  if (!variation || price === null || !period || !variation.currency) {
    return null;
  }

  return {
    variation,
    price,
    period,
    currency: variation.currency,
  };
}

/**
 * Per month, so that monthly and annual prices compare; null when the price is unknown
 */
function monthlyPrice(plugin: PendingPluginRequest): number | null {
  if (plugin.isFree) {
    return 0;
  }

  const shown = shownPrice(plugin);
  return shown ? monthlyAmount(shown.variation, shown.period) : null;
}

function comparePending(
  a: PendingPluginRequest,
  b: PendingPluginRequest,
  column: Exclude<PendingSortColumn, 'price'>,
): number {
  if (column === 'displayName') {
    return a.displayName.localeCompare(b.displayName, undefined, { sensitivity: 'base' });
  }

  if (column === 'numRequests') {
    return a.numRequests - b.numRequests;
  }

  // UTC as `Y-m-d H:i:s`, so the text order is the time order
  return a.lastRequestedAt.localeCompare(b.lastRequestedAt);
}

const DECISION_LABELS: Record<string, string> = {
  approved: 'Marketplace_RequestStatusApproved',
  declined: 'Marketplace_RequestStatusDeclined',
};

function decisionLabel(decision: string): string {
  return DECISION_LABELS[decision] ? translate(DECISION_LABELS[decision]) : decision;
}

function compareHistory(a: PluginRequestDecision, b: PluginRequestDecision, column: HistorySortColumn): number {
  if (column === 'numRequests') {
    return a.numRequests - b.numRequests;
  }

  if (column === 'decision') {
    // by the label shown, which a translation may order differently from the stored value
    return decisionLabel(a.decision).localeCompare(decisionLabel(b.decision), undefined, { sensitivity: 'base' });
  }

  // decidedAt is UTC as `Y-m-d H:i:s`, so the text order is the time order
  const textA = (column === 'decidedBy' ? a.decidedBy : a[column]) || '';
  const textB = (column === 'decidedBy' ? b.decidedBy : b[column]) || '';

  return textA.localeCompare(textB, undefined, { sensitivity: 'base' });
}

interface ManageRequestsSuperUserState {
  activeTab: Tab;
  pending: PendingPluginRequest[];
  sortColumn: PendingSortColumn;
  sortOrder: SortOrder;
  expandedPlugins: string[];
  closingPlugins: string[];
  decisions: PluginRequestDecision[];
  historySortColumn: HistorySortColumn;
  historySortOrder: SortOrder;
  historyRequestId: number;
  decliningPlugin: PendingPluginRequest | null;
  busyPlugins: string[];
  isInstalling: boolean;
  declineNote: string;
}

// AjaxHelper never settles a request that got no response at all (status 0), so stop waiting for it after this
const DECLINE_TIMEOUT_MS = 30000;

// what a decline answers once another superuser has decided the requests, or activating the plugin approved them
const NO_LONGER_PENDING_ERRORS = [
  'Marketplace_PluginRequestAlreadyDecided',
  'Marketplace_NoPendingPluginRequests',
  'Marketplace_PluginAlreadyActiveRequestsApproved',
];

export default defineComponent({
  props: {
    /** From Marketplace.getPendingPluginRequests, with the dates formatted. */
    pendingRequests: {
      type: Array as PropType<PendingPluginRequest[]>,
      required: true,
    },
    /** From Marketplace.getPluginRequestHistory, with the dates formatted. */
    history: {
      type: Array as PropType<PluginRequestDecision[]>,
      required: true,
    },
    installRequestedNonce: {
      type: String,
      required: true,
    },
    numUsers: {
      type: Number,
      required: true,
    },
    /** The most users a plan bought in the shop covers. */
    shopUserLimit: {
      type: Number,
      required: true,
    },
    /** Off until premium plugins can be added to the cart in bulk too, as both bulk actions ship together. */
    showInstallAllFree: Boolean,
  },
  components: {
    Alert,
    PluginRequestModal,
    SortableHeader,
  },
  directives: {
    PluginName,
  },
  data(): ManageRequestsSuperUserState {
    return {
      activeTab: 'pending',
      pending: [...this.pendingRequests],
      // the order Marketplace.getPendingPluginRequests returns
      sortColumn: 'lastRequestedAt',
      sortOrder: 'desc',
      expandedPlugins: [],
      closingPlugins: [],
      decisions: [...this.history],
      // the order Marketplace.getPluginRequestHistory returns
      historySortColumn: 'decidedAt',
      historySortOrder: 'desc',
      historyRequestId: 0,
      decliningPlugin: null,
      busyPlugins: [],
      isInstalling: false,
      declineNote: '',
    };
  },
  mounted() {
    window.addEventListener('pageshow', this.onPageShow);
  },
  beforeUnmount() {
    window.removeEventListener('pageshow', this.onPageShow);
  },
  computed: {
    /** Every label a row's action button can show, so each button is sized by the longest. */
    actionLabels(): string[] {
      return [
        translate('Marketplace_ApproveAndInstall'),
        translate('Marketplace_ContactSales'),
        translate('Marketplace_StartTrial30Days'),
        translate('Marketplace_AddToCart'),
      ];
    },
    tabs(): { id: Tab, label: string }[] {
      return [
        { id: 'pending', label: translate('Marketplace_PendingRequestsTab', `${this.pending.length}`) },
        { id: 'history', label: translate('CorePluginsAdmin_History') },
      ];
    },
    pendingColumns(): { id: PendingSortColumn, label: string }[] {
      return [
        { id: 'displayName', label: translate('General_Plugin') },
        { id: 'numRequests', label: translate('Marketplace_Requests') },
        { id: 'lastRequestedAt', label: translate('Marketplace_LastRequested') },
        { id: 'price', label: translate('General_Price') },
      ];
    },
    /** A null id is a column that cannot be sorted. */
    historyColumns(): { id: HistorySortColumn | null, label: string }[] {
      return [
        { id: 'displayName', label: translate('General_Plugin') },
        { id: 'numRequests', label: translate('Marketplace_Requests') },
        { id: 'decision', label: translate('Marketplace_Decision') },
        { id: 'decidedBy', label: translate('Marketplace_DecidedBy') },
        { id: null, label: translate('General_Note') },
        { id: 'decidedAt', label: translate('General_Date') },
      ];
    },
    sortedPending(): PendingPluginRequest[] {
      const column = this.sortColumn;
      const direction = this.sortOrder === 'asc' ? 1 : -1;

      return [...this.pending].sort((a, b) => {
        if (column === 'price') {
          const priceA = monthlyPrice(a);
          const priceB = monthlyPrice(b);

          // an unknown price is last whichever way the column is sorted
          if (priceA === null || priceB === null) {
            if (priceA !== priceB) {
              return priceA === null ? 1 : -1;
            }
          } else if (priceA !== priceB) {
            return (priceA - priceB) * direction;
          }
        } else {
          const result = comparePending(a, b, column);
          if (result !== 0) {
            return result * direction;
          }
        }

        return comparePending(b, a, 'lastRequestedAt') || comparePending(a, b, 'displayName');
      });
    },
    sortedHistory(): PluginRequestDecision[] {
      const column = this.historySortColumn;
      const direction = this.historySortOrder === 'asc' ? 1 : -1;

      return [...this.decisions].sort((a, b) => (compareHistory(a, b, column) * direction)
        || compareHistory(b, a, 'decidedAt')
        || compareHistory(a, b, 'displayName'));
    },
    declineText(): string {
      const numRequests = this.decliningPlugin?.numRequests || 0;

      return numRequests === 1
        ? translate('Marketplace_DeclineRequestTextOne')
        : translate('Marketplace_DeclineRequestTextMany', `${numRequests}`);
    },
    declineNoteLength(): number {
      return noteLength(this.declineNote);
    },
    isDeclineNoteTooLong(): boolean {
      return this.declineNoteLength > MAX_NOTE_LENGTH;
    },
    maxNoteLength(): number {
      return MAX_NOTE_LENGTH;
    },
    isOverShopUserLimit(): boolean {
      return this.numUsers > this.shopUserLimit;
    },
    hasPendingPaidPlugin(): boolean {
      return this.pending.some((plugin) => plugin.isFree === false);
    },
    showUserLimitBanner(): boolean {
      return this.isOverShopUserLimit && this.hasPendingPaidPlugin;
    },
    canInstallFreePlugins(): boolean {
      return this.pending.some((plugin) => plugin.isFree === true && plugin.canBeInstalled);
    },
    contactSalesUrl(): string {
      return externalRawLink('https://matomo.org/contact-sales/');
    },
  },
  methods: {
    /**
     * The arrow keys, Home and End move between the tabs and select the one they reach, as in the ARIA tabs pattern
     */
    onTabKeydown(event: KeyboardEvent) {
      // Alt+Left and Alt+Right stay the browser's Back and Forward
      if (event.altKey || event.ctrlKey || event.metaKey) {
        return;
      }

      const ids = this.tabs.map((tab) => tab.id);
      const current = ids.indexOf(this.activeTab);
      const next = {
        ArrowRight: (current + 1) % ids.length,
        ArrowLeft: (current - 1 + ids.length) % ids.length,
        Home: 0,
        End: ids.length - 1,
      }[event.key];
      if (next === undefined) {
        return;
      }

      event.preventDefault();
      this.activeTab = ids[next];
      (this.$el as HTMLElement).querySelector<HTMLElement>(`#manageRequestsTab-${ids[next]}`)?.focus();
    },
    isExpanded(plugin: PendingPluginRequest): boolean {
      return this.expandedPlugins.includes(plugin.pluginName);
    },
    isBusy(plugin: PendingPluginRequest): boolean {
      return this.busyPlugins.includes(plugin.pluginName);
    },
    isClosing(plugin: PendingPluginRequest): boolean {
      return this.closingPlugins.includes(plugin.pluginName);
    },
    toggleRequesters(plugin: PendingPluginRequest) {
      if (this.isExpanded(plugin)) {
        this.expandedPlugins = this.expandedPlugins.filter((name) => name !== plugin.pluginName);
        this.closingPlugins = [...this.closingPlugins, plugin.pluginName];
        return;
      }

      this.closingPlugins = this.closingPlugins.filter((name) => name !== plugin.pluginName);
      this.expandedPlugins = [...this.expandedPlugins, plugin.pluginName];
    },
    onRequestersClosed(plugin: PendingPluginRequest) {
      this.closingPlugins = this.closingPlugins.filter((name) => name !== plugin.pluginName);
    },
    sortPendingBy(column: PendingSortColumn) {
      this.sortOrder = nextSortOrder(column, this.sortColumn, this.sortOrder, FIRST_SORT_ORDER[column]);
      this.sortColumn = column;
    },
    sortHistoryBy(column: HistorySortColumn) {
      this.historySortOrder = nextSortOrder(
        column,
        this.historySortColumn,
        this.historySortOrder,
        FIRST_HISTORY_SORT_ORDER[column],
      );
      this.historySortColumn = column;
    },
    priceLabel(plugin: PendingPluginRequest): string {
      if (plugin.isFree) {
        return translate('Marketplace_Free');
      }

      const shown = shownPrice(plugin);
      if (!shown) {
        return '-';
      }

      const amountPeriod = translate(
        shown.period === PERIOD_MONTHLY ? 'Marketplace_PerMonthWithCurrency' : 'Marketplace_PerYearWithCurrency',
        shown.currency,
      );

      return translate('Marketplace_PriceFrom', `${formatAmount(shown.price)} ${amountPeriod}`);
    },
    /**
     * The link's nonce is single-use, so a second click would fail the install the first one started
     */
    onInstallClick(event: MouseEvent, isBusy: boolean) {
      if (isBusy || this.isInstalling) {
        event.preventDefault();
        return;
      }

      this.isInstalling = true;
    },
    onTrialClick(event: MouseEvent, isBusy: boolean) {
      if (isBusy) {
        event.preventDefault();
      }
    },
    onPageShow(event: PageTransitionEvent) {
      // a page restored from the back/forward cache still has the flag set by the click that left it
      if (event.persisted) {
        this.isInstalling = false;
      }
    },
    /**
     * Without a plugin name, the action installs every pending free plugin
     */
    installLink(pluginName?: string): string {
      return `?${MatomoUrl.stringify({
        ...MatomoUrl.urlParsed.value,
        idSite: MatomoUrl.parsed.value.idSite,
        module: 'Marketplace',
        action: 'installRequestedPlugins',
        nonce: this.installRequestedNonce,
        // null drops what the page's own URL may carry
        pluginName: pluginName || null,
        token_auth: null,
      })}`;
    },
    decisionLabel,
    requesterPanelId(plugin: PendingPluginRequest): string {
      return `manageRequestsSuperUserRequesters-${plugin.pluginName}`;
    },
    removePending(pluginName: string) {
      this.pending = this.pending.filter((plugin) => plugin.pluginName !== pluginName);
      this.expandedPlugins = this.expandedPlugins.filter((name) => name !== pluginName);
      this.closingPlugins = this.closingPlugins.filter((name) => name !== pluginName);
    },
    /**
     * Only the latest refresh is applied, as the refreshes after two declines can return out of order
     */
    refreshHistory(): Promise<void> {
      this.historyRequestId += 1;
      const requestId = this.historyRequestId;

      return AjaxHelper.fetch<PluginRequestDecision[]>({
        module: 'Marketplace',
        action: 'getPluginRequestHistory',
      }).then((decisions) => {
        if (requestId === this.historyRequestId) {
          this.decisions = decisions;
        }
      });
    },
    openDeclineDialog(plugin: PendingPluginRequest) {
      this.decliningPlugin = plugin;
      this.declineNote = '';

      const dialog = (this.$refs.declineDialog as ComponentPublicInstance).$el as HTMLElement;

      Matomo.helper.modalConfirm(
        dialog,
        {
          validation: () => {
            // a second click while the dialog closes would decline twice
            if (this.isDeclineNoteTooLong || this.isBusy(plugin)) {
              return;
            }

            const note = this.declineNote;
            $(dialog).closest('.modal').modal('close');
            this.decline(plugin, note);
          },
        },
        {
          onCloseEnd: () => {
            this.decliningPlugin = null;
          },
          focusSelector: '#declineRequestNote',
          classes: 'pluginRequestModal',
        },
      );
    },
    decline(plugin: PendingPluginRequest, note: string) {
      this.busyPlugins = [...this.busyPlugins, plugin.pluginName];

      // a decline given up on that is answered later must not enable the row while a retry is on its way
      let isAbandoned = false;
      const enableActions = () => {
        this.busyPlugins = this.busyPlugins.filter((name) => name !== plugin.pluginName);
      };
      const giveUp = window.setTimeout(() => {
        isAbandoned = true;
        enableActions();
        const notificationInstanceId = NotificationsStore.show({
          message: translate('Marketplace_DeclineRequestNoResponse'),
          context: 'error',
          id: 'pluginRequestDeclined',
          placeat: '#notificationContainer',
          type: 'transient',
        });
        NotificationsStore.scrollToNotification(notificationInstanceId);
      }, DECLINE_TIMEOUT_MS);

      AjaxHelper.post<{ value: number }>(
        {
          module: 'API',
          method: 'Marketplace.declinePluginRequest',
        },
        {
          pluginName: plugin.pluginName,
          note,
        },
      ).then((response) => {
        const numDeclined = response.value;

        this.removePending(plugin.pluginName);

        const notificationInstanceId = NotificationsStore.show({
          message: numDeclined === 1
            ? translate('Marketplace_RequestDeclinedOne')
            : translate('Marketplace_RequestDeclinedMany', `${numDeclined}`),
          context: 'success',
          id: 'pluginRequestDeclined',
          placeat: '#notificationContainer',
          type: 'transient',
        });
        NotificationsStore.scrollToNotification(notificationInstanceId);

        // not awaited, so the actions are enabled again without waiting for the history; AjaxHelper shows its errors
        this.refreshHistory().catch(() => undefined);
      }).catch((error: unknown) => {
        // AjaxHelper already shows the error. The row stays for another try, unless the requests are no longer pending
        // (the message arrives HTML-encoded, and in development mode a backtrace follows it after a space)
        const message = error instanceof ApiResponseError ? Matomo.helper.htmlDecode(error.message) : '';
        if (NO_LONGER_PENDING_ERRORS.some((key) => {
          const text = translate(key);
          return message === text || (message.startsWith(text) && /\s/.test(message.charAt(text.length)));
        })) {
          this.removePending(plugin.pluginName);
          this.refreshHistory().catch(() => undefined);
        }
      }).finally(() => {
        window.clearTimeout(giveUp);
        if (!isAbandoned) {
          enableActions();
        }
      });
    },
  },
});
</script>
