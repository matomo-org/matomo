<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <th class="marketplaceSortableHeader" :aria-sort="ariaSort">
    <button
      type="button"
      class="marketplaceSortableHeader__button"
      :data-sort="column"
      @click="$emit('sort', column)"
    >
      {{ label }}
      <span
        class="marketplaceSortableHeader__icon"
        :class="iconClass"
        aria-hidden="true"
      />
    </button>
  </th>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { SortOrder } from './sortOrder';

export default defineComponent({
  props: {
    column: {
      type: String,
      required: true,
    },
    label: {
      type: String,
      required: true,
    },
    sortColumn: {
      type: String,
      required: true,
    },
    sortOrder: {
      type: String as PropType<SortOrder>,
      required: true,
    },
  },
  emits: ['sort'],
  computed: {
    isActive(): boolean {
      return this.column === this.sortColumn;
    },
    ariaSort(): 'ascending' | 'descending' | 'none' {
      if (!this.isActive) {
        return 'none';
      }

      return this.sortOrder === 'asc' ? 'ascending' : 'descending';
    },
    iconClass(): string {
      if (!this.isActive) {
        return 'icon-chevron-down marketplaceSortableHeader__icon--inactive';
      }

      return this.sortOrder === 'asc' ? 'icon-chevron-up' : 'icon-chevron-down';
    },
  },
});
</script>
