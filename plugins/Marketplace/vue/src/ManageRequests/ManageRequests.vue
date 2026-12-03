<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <ContentBlock
    :content-title="translate('Marketplace_ManageRequests')"
    class="manageRequests"
  >
    <div v-if="requests.length === 0" class="manageRequests__empty">
      <h3 class="manageRequests__emptyTitle">{{ translate('Marketplace_NoPluginRequestsYet') }}</h3>
      <p>{{ translate('Marketplace_NoPluginRequestsYetHelp') }}</p>
      <a class="btn" :href="marketplaceUrl">{{ translate('Marketplace_BrowseMarketplace') }}</a>
    </div>

    <template v-else>
      <p class="manageRequests__intro">{{ translate('Marketplace_ManageRequestsIntro') }}</p>

      <table v-content-table class="manageRequests__table">
        <thead>
        <tr>
          <th
            v-for="column in columns"
            :key="column.id"
            :aria-sort="sortColumn === column.id ? `${sortOrder}ending` : 'none'"
          >
            <button
              type="button"
              class="manageRequests__sort"
              :data-sort="column.id"
              @click="sortBy(column.id)"
            >
              {{ column.label }}
              <span
                class="manageRequests__sortIcon"
                :class="sortIconClass(column.id)"
                aria-hidden="true"
              />
            </button>
          </th>
          <th>{{ translate('Marketplace_YourNote') }}</th>
          <th>{{ translate('Marketplace_SuperUserNote') }}</th>
        </tr>
        </thead>
        <tbody>
        <tr
          v-for="request in sortedRequests"
          :key="request.pluginName"
          class="manageRequests__row"
          :data-plugin="request.pluginName"
        >
          <td class="manageRequests__plugin">{{ request.displayName }}</td>
          <td class="manageRequests__requestedOn">{{ request.requestedAtPretty }}</td>
          <td>
            <span
              class="manageRequests__status"
              :class="`manageRequests__status--${request.status}`"
            >{{ statusLabel(request.status) }}</span>
          </td>
          <td>
            <span
              class="manageRequests__note"
              :title="request.message || undefined"
            >{{ request.message || '-' }}</span>
          </td>
          <td>
            <span
              class="manageRequests__note manageRequests__decisionNote"
              :title="request.decisionNote || undefined"
            >{{ request.decisionNote || '-' }}</span>
          </td>
        </tr>
        </tbody>
      </table>
    </template>
  </ContentBlock>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import {
  ContentBlock,
  ContentTable,
  MatomoUrl,
  translate,
} from 'CoreHome';

export interface PluginRequestOfUser {
  pluginName: string;
  displayName: string;
  requestType: 'trial' | 'install';
  requestedAt: string;
  requestedAtPretty: string;
  message: string | null;
  status: 'pending' | 'approved' | 'declined';
  decisionNote: string | null; // only for a declined request
}

const STATUS_LABELS: Record<string, string> = {
  pending: 'Marketplace_RequestStatusPending',
  approved: 'Marketplace_RequestStatusApproved',
  declined: 'Marketplace_RequestStatusDeclined',
};

type SortColumn = 'displayName' | 'requestedAt' | 'status';

type SortOrder = 'asc' | 'desc';

const FIRST_SORT_ORDER: Record<SortColumn, SortOrder> = {
  displayName: 'asc',
  requestedAt: 'desc',
  status: 'asc',
};

function statusLabel(status: string): string {
  return STATUS_LABELS[status] ? translate(STATUS_LABELS[status]) : status;
}

function compareRequests(a: PluginRequestOfUser, b: PluginRequestOfUser, column: SortColumn): number {
  if (column === 'status') {
    // by the label shown, which a translation may order differently from the stored value
    return statusLabel(a.status).localeCompare(statusLabel(b.status), undefined, { sensitivity: 'base' });
  }

  // requestedAt is UTC as `Y-m-d H:i:s`, so the text order is the time order
  return a[column].localeCompare(b[column], undefined, { sensitivity: 'base' });
}

interface ManageRequestsState {
  sortColumn: SortColumn;
  sortOrder: SortOrder;
}

export default defineComponent({
  props: {
    /** The current user's requests, newest first, from Marketplace.getMyPluginRequests. */
    requests: {
      type: Array as PropType<PluginRequestOfUser[]>,
      required: true,
    },
  },
  components: {
    ContentBlock,
  },
  directives: {
    ContentTable,
  },
  data(): ManageRequestsState {
    return {
      sortColumn: 'requestedAt',
      sortOrder: 'desc',
    };
  },
  computed: {
    columns(): { id: SortColumn, label: string }[] {
      return [
        { id: 'displayName', label: translate('General_Plugin') },
        { id: 'requestedAt', label: translate('Marketplace_RequestedOn') },
        { id: 'status', label: translate('CorePluginsAdmin_Status') },
      ];
    },
    sortedRequests(): PluginRequestOfUser[] {
      const column = this.sortColumn;
      const direction = this.sortOrder === 'asc' ? 1 : -1;

      return [...this.requests].sort((a, b) => (compareRequests(a, b, column) * direction)
        || compareRequests(b, a, 'requestedAt')
        || compareRequests(a, b, 'displayName'));
    },
    marketplaceUrl(): string {
      const { idSite, period, date } = MatomoUrl.urlParsed.value;

      return `?${MatomoUrl.stringify({
        module: 'Marketplace',
        action: 'overview',
        idSite,
        period,
        date,
      })}`;
    },
  },
  methods: {
    statusLabel,
    sortBy(column: SortColumn) {
      if (this.sortColumn === column) {
        this.sortOrder = this.sortOrder === 'asc' ? 'desc' : 'asc';
      } else {
        this.sortColumn = column;
        this.sortOrder = FIRST_SORT_ORDER[column];
      }
    },
    sortIconClass(column: SortColumn): string {
      if (this.sortColumn !== column) {
        return 'icon-chevron-down manageRequests__sortIcon--inactive';
      }

      return this.sortOrder === 'asc' ? 'icon-chevron-up' : 'icon-chevron-down';
    },
  },
});
</script>
