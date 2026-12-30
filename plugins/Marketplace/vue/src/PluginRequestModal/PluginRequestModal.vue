<!--
  Matomo - free/libre analytics platform
  @link https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div class="ui-confirm pluginRequestModal__dialog">
    <button
      type="button"
      class="btn-close modal-close"
      :aria-label="translate('General_Close')"
    ><span class="icon-close"></span></button>
    <h2 class="pluginRequestModal__title">{{ title }}</h2>
    <p class="pluginRequestModal__intro">{{ intro }}</p>
    <div>
      <label class="pluginRequestModal__label" :for="inputId">{{ label }}</label>
      <!-- no maxlength: it cuts a pasted note short without saying so -->
      <textarea
        :id="inputId"
        class="materialize-textarea pluginRequestModal__input"
        :placeholder="placeholder"
        :aria-invalid="invalid ? 'true' : undefined"
        :aria-describedby="errorMessage ? errorId : undefined"
        :value="modelValue"
        @input="onInput"
      />
    </div>
    <!-- aria-live rather than role="alert": modalConfirm turns every [role] element into a footer button.
         Always rendered, as screen readers announce a change to a live region but not always a new one. -->
    <p
      :id="errorId"
      class="pluginRequestModal__error"
      aria-live="polite"
    >{{ errorMessage }}</p>
    <input role="no" type="button" :value="translate('General_Cancel')"/>
    <!-- a filled button rather than a footer link, which leaves closing the dialog to the caller -->
    <input role="validation" type="button" :value="submitLabel"/>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';
import { translate } from 'CoreHome';

export default defineComponent({
  props: {
    title: {
      type: String,
      required: true,
    },
    intro: {
      type: String,
      required: true,
    },
    label: {
      type: String,
      required: true,
    },
    inputId: {
      type: String,
      required: true,
    },
    placeholder: {
      type: String,
      default: '',
    },
    invalid: {
      type: Boolean,
      default: false,
    },
    errorId: {
      type: String,
      required: true,
    },
    errorMessage: {
      type: String,
      default: '',
    },
    submitLabel: {
      type: String,
      required: true,
    },
    modelValue: {
      type: String,
      default: '',
    },
  },
  emits: ['update:modelValue'],
  methods: {
    translate,
    onInput(event: Event) {
      this.$emit('update:modelValue', (event.target as HTMLTextAreaElement).value);
    },
  },
});
</script>
