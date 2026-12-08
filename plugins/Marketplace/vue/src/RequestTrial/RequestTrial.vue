<!--
  Matomo - free/libre analytics platform
  @link https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div class="ui-confirm requestPlugin" ref="confirm">
    <button
      type="button"
      class="btn-close modal-close"
      :aria-label="translate('General_Close')"
    ><span class="icon-close"></span></button>
    <h2 class="requestPlugin__title">{{ translate(
      isInstallRequest ? 'Marketplace_RequestInstallTitle' : 'Marketplace_RequestTrialTitle',
      plugin?.displayName,
    ) }}</h2>
    <p class="requestPlugin__intro">{{ translate(
      isInstallRequest ? 'Marketplace_RequestInstallIntro' : 'Marketplace_RequestTrialIntro',
    ) }}</p>
    <div class="requestPlugin__message">
      <label class="requestPlugin__label" for="requestPluginMessage">{{ translate('Marketplace_RequestMessageLabel') }}</label>
      <!-- no maxlength: it cuts a pasted note short without saying so -->
      <textarea
        id="requestPluginMessage"
        class="materialize-textarea requestPlugin__messageInput"
        :placeholder="translate('Marketplace_RequestMessagePlaceholder')"
        :aria-invalid="isNoteTooLong ? 'true' : undefined"
        :aria-describedby="errorMessage ? 'requestPluginError' : undefined"
        v-model="message"
      />
    </div>
    <!-- aria-live rather than role="alert": modalConfirm turns every [role] element into a footer button.
         Always rendered, as screen readers announce a change to a live region but not always a new one. -->
    <p
      id="requestPluginError"
      class="requestPlugin__error"
      aria-live="polite"
    >{{ errorMessage }}</p>
    <input role="no" type="button" :value="translate('General_Cancel')"/>
    <!-- a filled button rather than a footer link, which leaves closing the dialog to us -->
    <input role="validation" type="button" :value="translate('Marketplace_SendRequest')"/>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';

import {
  AjaxHelper,
  Matomo,
  NotificationsStore,
  translate,
} from 'CoreHome';
import { PluginCard } from '../types';
import manageRequestsUrl from '../ManageRequests/manageRequestsUrl';
import { MAX_NOTE_LENGTH, noteLength } from './noteLength';

// what AjaxHelper.post() rejects with, untranslated, when a request fails without an API error message
const AJAX_FALLBACK_ERRORS = [
  'Something went wrong',
  'Request was possibly aborted',
  'Rate Limit was exceed',
  'Session timed out',
];

// AjaxHelper never settles a request that got no response at all (status 0), so stop waiting for it after this
const SEND_TIMEOUT_MS = 30000;

export default defineComponent({
  props: {
    modelValue: {
      type: Object as PropType<PluginCard | null>,
      default: () => null,
    },
  },
  emits: ['update:modelValue', 'trialRequested'],
  data() {
    return {
      message: '',
      isSending: false,
      sendError: '',
      // false from the moment the dialog starts closing, before onCloseEnd clears modelValue
      isOpen: false,
      // tells a response which opening of the dialog sent it
      dialogId: 0,
      // the opening whose request went through: its other sends then report nothing, success, failure or timeout
      sentDialogId: -1,
    };
  },
  watch: {
    modelValue(newValue) {
      if (!newValue) {
        return;
      }

      this.dialogId += 1;
      this.message = '';
      this.isSending = false;
      this.sendError = '';
      this.isOpen = true;

      Matomo.helper.modalConfirm(
        this.$refs.confirm as HTMLElement,
        {
          // the dialog stays open until the request is saved, so a failed one keeps its note for another try
          validation: () => {
            if (!this.isSending && !this.isNoteTooLong) {
              this.requestTrial(newValue);
            }
          },
        },
        {
          onCloseStart: () => {
            this.isOpen = false;
          },
          onCloseEnd: () => {
            this.$emit('update:modelValue', null);
          },
          // the message box rather than the footer's last button, so typing does not end up there
          focusSelector: '#requestPluginMessage',
          classes: 'requestPluginModal',
        },
      );
    },
  },
  computed: {
    plugin(): PluginCard {
      return this.modelValue as PluginCard;
    },
    /** The card offers an install to request rather than a trial. */
    isInstallRequest(): boolean {
      return !!this.plugin?.canInstallBeRequested;
    },
    noteLength(): number {
      return noteLength(this.message);
    },
    isNoteTooLong(): boolean {
      return this.noteLength > MAX_NOTE_LENGTH;
    },
    errorMessage(): string {
      if (this.isNoteTooLong) {
        return translate('Marketplace_PluginRequestNoteTooLong', `${this.noteLength}`, `${MAX_NOTE_LENGTH}`);
      }

      return this.sendError;
    },
  },
  methods: {
    requestTrial(plugin: PluginCard) {
      const { dialogId } = this;
      const isDialogOpen = () => dialogId === this.dialogId && this.isOpen;
      const showError = (message: string) => {
        if (isDialogOpen()) {
          this.sendError = message;
          return;
        }

        // closed while sending, so the dialog can no longer say it failed
        NotificationsStore.show({
          message,
          context: 'error',
          id: 'requestTrialFailed',
          placeat: '#notificationContainer',
          type: 'transient',
        });
      };

      this.isSending = true;
      this.sendError = '';

      // a request given up on that fails later is ignored, so it cannot settle a retry sent meanwhile; if it
      // succeeds, the request stands and is reported. Once one send of this opening went through, the others
      // stay quiet whatever they answer
      let isAbandoned = false;
      const giveUp = window.setTimeout(() => {
        isAbandoned = true;
        if (dialogId === this.dialogId) {
          this.isSending = false;
        }
        if (this.sentDialogId !== dialogId) {
          showError(translate('Marketplace_PluginRequestSendFailed'));
        }
      }, SEND_TIMEOUT_MS);

      AjaxHelper.post(
        {
          module: 'API',
          method: this.isInstallRequest ? 'Marketplace.requestInstall' : 'Marketplace.requestTrial',
        },
        { pluginName: plugin.name, message: this.message },
        { createErrorNotification: false },
      ).then(() => {
        if (this.sentDialogId === dialogId) {
          return;
        }

        this.sentDialogId = dialogId;
        if (isDialogOpen()) {
          $(this.$refs.confirm as HTMLElement).closest('.modal').modal('close');
        }

        const notificationInstanceId = NotificationsStore.show({
          message: translate('Marketplace_PluginRequestSent', `<a href="${manageRequestsUrl()}">`, '</a>'),
          context: 'success',
          id: 'requestTrialSuccess',
          placeat: '#notificationContainer',
          type: 'transient',
        });

        NotificationsStore.scrollToNotification(notificationInstanceId);

        this.$emit('trialRequested');
      }).catch((error: Error) => {
        if (isAbandoned || this.sentDialogId === dialogId) {
          return;
        }

        showError(!error.message || AJAX_FALLBACK_ERRORS.includes(error.message)
          ? translate('Marketplace_PluginRequestSendFailed')
          : Matomo.helper.htmlDecode(error.message));
      }).finally(() => {
        window.clearTimeout(giveUp);
        if (!isAbandoned && dialogId === this.dialogId) {
          this.isSending = false;
        }
      });
    },
  },
});
</script>
