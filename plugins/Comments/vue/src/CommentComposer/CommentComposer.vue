<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <div
    class="commentComposer"
    :class="{ 'commentComposer--compact': mode !== 'comment' }"
  >
    <div class="commentComposer__field">
      <div
        class="commentComposer__backdrop"
        ref="backdrop"
        aria-hidden="true"
      ><template
        v-for="(segment, index) in segments"
        :key="index"
      ><span
        v-if="segment.isMention"
        class="commentComposer__mention"
      >{{ segment.text }}</span><template v-else>{{ segment.text }}</template></template>{{ '\n' }}</div>
      <textarea
        ref="textarea"
        class="commentComposer__textarea browser-default"
        rows="2"
        :value="text"
        :placeholder="placeholder || translate('Comments_ComposerPlaceholder')"
        :aria-label="ariaLabel || translate('Comments_ComposerLabel')"
        :aria-describedby="counterId"
        role="combobox"
        aria-autocomplete="list"
        :aria-expanded="isSuggesting ? 'true' : 'false'"
        :aria-controls="listId"
        :aria-activedescendant="activeOptionId"
        :disabled="isSubmitting"
        @input="onInput"
        @keydown="onKeydown"
        @click="updateMentionQuery"
        @scroll="syncScroll"
        @blur="onBlur"
      />
      <ul
        v-if="isSuggesting"
        :id="listId"
        class="commentComposer__suggestions"
        role="listbox"
        :aria-label="translate('Comments_MentionSuggestions')"
      >
        <!-- the focus stays in the text area (aria-activedescendant): options are not focusable -->
        <!-- eslint-disable vuejs-accessibility/interactive-supports-focus -->
        <!-- eslint-disable vuejs-accessibility/mouse-events-have-key-events -->
        <li
          v-for="(user, index) in suggestions"
          :id="`${listId}-${index}`"
          :key="user.login"
          class="commentComposer__suggestion"
          :class="{ 'commentComposer__suggestion--active': index === activeIndex }"
          role="option"
          :aria-selected="index === activeIndex ? 'true' : 'false'"
          @mousedown.prevent="selectMention(user.login)"
          @mouseenter="activeIndex = index"
        >
          <span
            class="commentComposer__suggestionAvatar"
            aria-hidden="true"
          >{{ initials(user.login) }}</span>
          <span class="commentComposer__suggestionName">{{ user.name }}</span>
        </li>
        <!-- eslint-enable vuejs-accessibility/interactive-supports-focus -->
        <!-- eslint-enable vuejs-accessibility/mouse-events-have-key-events -->
      </ul>
      <div
        v-else-if="mentionQuery !== null && isAtMentionLimit"
        class="commentComposer__suggestions commentComposer__suggestions--empty
          commentComposer__mentionLimit"
        role="status"
      >{{ translate('Comments_MentionLimitHint', maxMentions) }}</div>
      <div
        v-else-if="mentionQuery !== null && !isLoadingSuggestions && noSuggestions"
        class="commentComposer__suggestions commentComposer__suggestions--empty"
        role="status"
      >{{ translate('Comments_NoMentionSuggestions') }}</div>
    </div>

    <!-- edits never notify (security finding F-01, see docs/REPORT.md) -->
    <div
      v-if="mode === 'edit'"
      class="commentComposer__editHint"
    >
      <Alert severity="info">{{ translate('Comments_EditMentionsHint') }}</Alert>
    </div>

    <!-- a failed post or save (e.g. the rate limit): what was typed and attached stays -->
    <div
      v-if="submitError"
      class="commentComposer__error"
      role="alert"
    >
      <Alert severity="danger">{{ submitError }}</Alert>
    </div>

    <ul
      v-if="embeds.length"
      class="commentComposer__embeds"
      :aria-label="translate('Comments_AttachedReports')"
    >
      <li
        v-for="(embed, index) in embeds"
        :key="index"
        class="commentComposer__embed"
      >
        <span
          :class="embed.type === 'kpi' ? 'icon-chart-line' : 'icon-table'"
          aria-hidden="true"
        />
        <span class="commentComposer__embedLabel">{{ embed.label }}</span>
        <button
          type="button"
          class="commentComposer__embedRemove"
          :aria-label="translate('Comments_RemoveReport', embed.label)"
          :title="translate('Comments_RemoveReport', embed.label)"
          @click="removeEmbed(index)"
        ><span
          class="icon-close"
          aria-hidden="true"
        /></button>
      </li>
    </ul>

    <ReportPicker
      v-if="isPicking"
      :site-id="reference.siteId"
      :defaults="embedDefaults"
      @attach="attach"
      @cancel="closePicker"
    />

    <div class="commentComposer__footer">
      <div class="commentComposer__tools">
        <button
          v-if="allowEmbeds"
          ref="attachButton"
          type="button"
          class="btn-flat commentComposer__tool commentComposer__attach"
          :disabled="embeds.length >= maxEmbeds || isSubmitting"
          :title="embeds.length >= maxEmbeds ? translate('Comments_ErrorTooManyEmbeds', maxEmbeds) : ''"
          :aria-expanded="isPicking ? 'true' : 'false'"
          @click="togglePicker"
        >
          <span
            class="icon-chart-bar"
            aria-hidden="true"
          />
          {{ translate('Comments_AttachReport') }}
        </button>
        <button
          type="button"
          class="btn-flat commentComposer__tool commentComposer__mentionButton"
          :disabled="isSubmitting"
          @click="startMention"
        >
          <span
            class="icon-user"
            aria-hidden="true"
          />
          {{ translate('Comments_Mention') }}
        </button>
      </div>
      <div class="commentComposer__actions">
        <span
          :id="counterId"
          class="commentComposer__counter"
          :class="{ 'commentComposer__counter--over': isTooLong }"
          aria-live="polite"
        ><template v-if="showsCounter">{{ translate(
          'Comments_CharacterCounter',
          formatNumber(length),
          formatNumber(maxLength),
        ) }}</template></span>
        <button
          v-if="mode !== 'comment'"
          type="button"
          class="btn-flat commentComposer__cancel"
          :disabled="isSubmitting"
          @click="cancel"
        >{{ translate('General_Cancel') }}</button>
        <button
          type="button"
          class="btn commentComposer__submit"
          :disabled="!canSubmit"
          @click="submitComment"
        >{{ submitLabel || translate('Comments_PostComment') }}</button>
      </div>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { Alert, NumberFormatter, translate } from 'CoreHome';
import ReportPicker from '../ReportPicker/ReportPicker.vue';
import { errorText, fetchMentionableUsers } from '../api';
import { clearDraft, getDraft, saveDraft } from '../drafts';
import {
  characterCount,
  countMentions,
  COUNTER_THRESHOLD,
  highlightMentions,
  insertMention,
  MAX_LENGTH,
  MAX_MENTIONS,
  mentionQueryAt,
  TextSegment,
} from '../text';
import {
  EmbedDefaults,
  EmbedInput,
  MentionableUser,
  PendingEmbed,
  ThreadReference,
} from '../types';

const MAX_EMBEDS = 3;
const SUGGESTION_DELAY_MS = 150;

let instanceCounter = 0;

export interface ComposerState {
  text: string;
  embeds: PendingEmbed[];
  isPicking: boolean;
  isSubmitting: boolean;
  // why the last post or save failed, shown under the text area until it is changed or sent again
  submitError: string;
  mentionQuery: string|null;
  mentionStart: number;
  suggestions: MentionableUser[];
  // the query the suggestions are for: only those can be selected
  suggestionsQuery: string|null;
  suggestionRequest: number;
  isLoadingSuggestions: boolean;
  activeIndex: number;
  knownLogins: string[];
  uid: number;
  suggestionTimer: ReturnType<typeof setTimeout>|null;
  // (a Map: typed text such as "constructor" must never hit a property of a plain object)
  suggestionCache: Map<string, MentionableUser[]>;
}

/**
 * The text area to write a comment, a reply or an edit, with @mention suggestions and attached
 * reports. What was typed is only cleared once the server saved it.
 */
export default defineComponent({
  props: {
    reference: {
      type: Object as PropType<ThreadReference>,
      required: true,
    },
    mode: {
      type: String as PropType<'comment'|'reply'|'edit'>,
      default: 'comment',
    },
    initialText: {
      type: String,
      default: '',
    },
    // the logins the initial text mentions, highlighted from the start
    initialMentions: {
      type: Array as PropType<string[]>,
      default: () => [],
    },
    allowEmbeds: {
      type: Boolean,
      default: true,
    },
    embedDefaults: {
      type: Object as PropType<EmbedDefaults>,
      default: () => ({}),
    },
    placeholder: {
      type: String,
      default: '',
    },
    ariaLabel: {
      type: String,
      default: '',
    },
    submitLabel: {
      type: String,
      default: '',
    },
    autofocus: Boolean,
    // where what is typed is kept until it is posted (see drafts.ts); empty for none
    draftKey: {
      type: String,
      default: '',
    },
    // posts the comment; rejects to keep the text
    submit: {
      type: Function as PropType<(text: string, embeds: EmbedInput[]) => Promise<void>>,
      required: true,
    },
  },
  emits: ['cancel'],
  components: {
    Alert,
    ReportPicker,
  },
  data(): ComposerState {
    instanceCounter += 1;
    const draft = this.draftKey ? getDraft(this.draftKey) : undefined;

    return {
      text: draft ? draft.text : this.initialText,
      embeds: draft ? [...draft.embeds] : [],
      isPicking: false,
      isSubmitting: false,
      submitError: '',
      mentionQuery: null,
      mentionStart: 0,
      suggestions: [],
      suggestionsQuery: null,
      suggestionRequest: 0,
      isLoadingSuggestions: false,
      activeIndex: 0,
      knownLogins: draft ? [...draft.mentions] : [...this.initialMentions],
      uid: instanceCounter,
      suggestionTimer: null,
      suggestionCache: new Map(),
    };
  },
  watch: {
    text() {
      this.keepDraft();
    },
    embeds: {
      deep: true,
      handler() {
        this.keepDraft();
      },
    },
    reference: {
      deep: true,
      handler() {
        // other conversation, maybe other users: forget what was suggested
        this.suggestionCache = new Map();
        this.closeSuggestions();
      },
    },
  },
  mounted() {
    this.resize();
    if (this.autofocus) {
      this.focus(true);
    }
  },
  beforeUnmount() {
    if (this.suggestionTimer) {
      clearTimeout(this.suggestionTimer);
    }
  },
  computed: {
    listId(): string {
      return `commentComposerSuggestions${this.uid}`;
    },
    counterId(): string {
      return `commentComposerCounter${this.uid}`;
    },
    activeOptionId(): string|undefined {
      return this.isSuggesting ? `${this.listId}-${this.activeIndex}` : undefined;
    },
    isSuggesting(): boolean {
      return this.mentionQuery !== null && this.suggestionsQuery === this.mentionQuery
        && this.suggestions.length > 0 && !this.isAtMentionLimit;
    },
    // the comment mentions as many users as allowed: no more suggestions, a hint instead
    isAtMentionLimit(): boolean {
      return countMentions(this.text, this.knownLogins) >= MAX_MENTIONS;
    },
    maxMentions(): number {
      return MAX_MENTIONS;
    },
    noSuggestions(): boolean {
      return this.mentionQuery !== null && this.mentionQuery.length > 0
        && this.suggestionsQuery === this.mentionQuery && this.suggestions.length === 0;
    },
    length(): number {
      return characterCount(this.text);
    },
    maxLength(): number {
      return MAX_LENGTH;
    },
    maxEmbeds(): number {
      return MAX_EMBEDS;
    },
    isTooLong(): boolean {
      return this.length > MAX_LENGTH;
    },
    showsCounter(): boolean {
      return this.length >= COUNTER_THRESHOLD;
    },
    canSubmit(): boolean {
      return !this.isSubmitting && this.text.trim() !== '' && !this.isTooLong;
    },
    segments(): TextSegment[] {
      return highlightMentions(this.text, this.knownLogins);
    },
  },
  methods: {
    translate,
    formatNumber(value: number): string {
      return NumberFormatter.formatNumber(value, 0, 0);
    },
    initials(login: string): string {
      const local = login.split('@')[0] || login;
      const words = local.split(/[^\p{L}\p{N}]+/u).filter((word) => word !== '');
      return ((words[0] || local).charAt(0) + (words[1] ? words[1].charAt(0) : '')).toUpperCase();
    },
    focus(atEnd = false) {
      const textarea = this.$refs.textarea as HTMLTextAreaElement|undefined;
      if (!textarea) {
        return;
      }
      textarea.focus();
      if (atEnd) {
        const end = textarea.value.length;
        textarea.setSelectionRange(end, end);
      }
    },
    onInput(event: Event) {
      this.text = (event.target as HTMLTextAreaElement).value;
      this.submitError = '';
      this.resize();
      this.updateMentionQuery();
    },
    resize() {
      const textarea = this.$refs.textarea as HTMLTextAreaElement|undefined;
      if (!textarea) {
        return;
      }
      textarea.style.height = 'auto';
      textarea.style.height = `${textarea.scrollHeight + 2}px`;
      this.syncScroll();
    },
    syncScroll() {
      const textarea = this.$refs.textarea as HTMLTextAreaElement|undefined;
      const backdrop = this.$refs.backdrop as HTMLElement|undefined;
      if (textarea && backdrop) {
        backdrop.scrollTop = textarea.scrollTop;
      }
    },
    onBlur() {
      // a click in the suggestions list is handled on mousedown, before the blur
      this.closeSuggestions();
    },
    updateMentionQuery() {
      const textarea = this.$refs.textarea as HTMLTextAreaElement|undefined;
      if (!textarea || textarea.selectionStart !== textarea.selectionEnd) {
        this.closeSuggestions();
        return;
      }
      const found = mentionQueryAt(this.text, textarea.selectionStart);
      if (!found) {
        this.closeSuggestions();
        return;
      }
      if (found.query === this.mentionQuery && found.start === this.mentionStart) {
        return;
      }
      this.mentionQuery = found.query;
      this.mentionStart = found.start;
      // the suggestions of the previous query can't be selected any more (Enter would mention the
      // wrong person)
      this.suggestions = [];
      this.suggestionsQuery = null;
      this.activeIndex = 0;
      if (this.isAtMentionLimit) {
        // nothing to suggest: the hint is shown
        return;
      }
      this.loadSuggestions(found.query);
    },
    loadSuggestions(query: string) {
      if (this.suggestionTimer) {
        clearTimeout(this.suggestionTimer);
      }
      this.suggestionRequest += 1;
      const request = this.suggestionRequest;
      const cached = this.suggestionCache.get(query);
      if (cached) {
        this.showSuggestions(query, cached);
        return;
      }
      this.isLoadingSuggestions = true;
      const reference = { ...this.reference };
      this.suggestionTimer = setTimeout(() => {
        fetchMentionableUsers(reference, query).then((users) => {
          this.suggestionCache.set(query, users);
          // only the answer to the latest request, for the conversation it was asked for
          if (request === this.suggestionRequest && this.mentionQuery === query
            && JSON.stringify(reference) === JSON.stringify(this.reference)) {
            this.showSuggestions(query, users);
          }
        }).catch(() => {
          if (request === this.suggestionRequest && this.mentionQuery === query
            && JSON.stringify(reference) === JSON.stringify(this.reference)) {
            this.showSuggestions(query, []);
          }
        }).finally(() => {
          if (request === this.suggestionRequest) {
            this.isLoadingSuggestions = false;
          }
        });
      }, SUGGESTION_DELAY_MS);
    },
    showSuggestions(query: string, users: MentionableUser[]) {
      this.suggestions = users;
      this.suggestionsQuery = query;
      this.activeIndex = 0;
      this.isLoadingSuggestions = false;
    },
    closeSuggestions() {
      this.suggestionRequest += 1;
      this.mentionQuery = null;
      this.suggestions = [];
      this.suggestionsQuery = null;
      this.activeIndex = 0;
      this.isLoadingSuggestions = false;
    },
    keepDraft() {
      if (this.draftKey) {
        saveDraft(this.draftKey, {
          text: this.text,
          embeds: this.embeds,
          mentions: this.knownLogins,
        });
      }
    },
    selectMention(login: string) {
      const textarea = this.$refs.textarea as HTMLTextAreaElement;
      const result = insertMention(this.text, this.mentionStart, textarea.selectionStart, login);
      this.text = result.text;
      if (this.knownLogins.indexOf(login) === -1) {
        this.knownLogins.push(login);
      }
      this.closeSuggestions();
      this.$nextTick(() => {
        textarea.value = this.text;
        textarea.focus();
        textarea.setSelectionRange(result.caret, result.caret);
        this.resize();
      });
    },
    startMention() {
      const textarea = this.$refs.textarea as HTMLTextAreaElement;
      const caret = textarea.selectionStart ?? this.text.length;
      const before = this.text.substring(0, caret);
      const needsSpace = before !== '' && !/\s$/.test(before);
      const insert = `${needsSpace ? ' ' : ''}@`;
      this.text = `${before}${insert}${this.text.substring(caret)}`;
      this.$nextTick(() => {
        textarea.value = this.text;
        textarea.focus();
        const position = caret + insert.length;
        textarea.setSelectionRange(position, position);
        this.resize();
        this.updateMentionQuery();
      });
    },
    onKeydown(event: KeyboardEvent) {
      if (this.isSuggesting) {
        if (event.key === 'ArrowDown') {
          event.preventDefault();
          this.activeIndex = (this.activeIndex + 1) % this.suggestions.length;
          return;
        }
        if (event.key === 'ArrowUp') {
          event.preventDefault();
          const count = this.suggestions.length;
          this.activeIndex = (this.activeIndex - 1 + count) % count;
          return;
        }
        if ((event.key === 'Enter' || event.key === 'Tab') && !event.metaKey && !event.ctrlKey) {
          event.preventDefault();
          this.selectMention(this.suggestions[this.activeIndex].login);
          return;
        }
        if (event.key === 'Escape') {
          event.preventDefault();
          event.stopPropagation();
          this.closeSuggestions();
          return;
        }
      }

      if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        this.submitComment();
        return;
      }
      if (event.key === 'Escape' && this.mode !== 'comment') {
        event.preventDefault();
        this.cancel();
      }
    },
    togglePicker() {
      this.isPicking = !this.isPicking;
    },
    closePicker() {
      this.isPicking = false;
      this.$nextTick(() => {
        (this.$refs.attachButton as HTMLElement|undefined)?.focus();
      });
    },
    attach(embed: PendingEmbed) {
      if (this.embeds.length < MAX_EMBEDS) {
        this.embeds.push(embed);
      }
      this.isPicking = false;
      this.$nextTick(() => this.focus(true));
    },
    removeEmbed(index: number) {
      this.embeds.splice(index, 1);
      this.$nextTick(() => this.focus(true));
    },
    cancel() {
      if (this.draftKey) {
        clearDraft(this.draftKey);
      }
      this.$emit('cancel');
    },
    submitComment() {
      if (!this.canSubmit) {
        return;
      }
      this.isSubmitting = true;
      this.submitError = '';
      this.closeSuggestions();
      const embeds: EmbedInput[] = this.embeds.map((embed) => ({
        report: embed.report,
        metric: embed.metric,
        period: embed.period,
        date: embed.date,
        segment: embed.segment,
        limit: embed.limit,
      }));

      this.submit(this.text, embeds).then(() => {
        if (this.draftKey) {
          clearDraft(this.draftKey);
        }
        if (this.mode === 'comment') {
          this.text = '';
          this.embeds = [];
          this.knownLogins = [];
          this.$nextTick(() => {
            this.resize();
            this.focus();
          });
        }
      }).catch((error) => {
        // shown here, inline; the text, the attached reports and the reply target stay (also in
        // drafts.ts)
        this.submitError = errorText(error);
        this.$nextTick(() => this.focus());
      }).finally(() => {
        this.isSubmitting = false;
      });
    },
  },
});
</script>
