<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <article
    :id="`comment-${comment.id}`"
    ref="root"
    class="commentItem"
    :class="{
      'commentItem--reply': isReply,
      'commentItem--deleted': comment.isDeleted,
      'commentItem--highlighted': isHighlighted,
    }"
    tabindex="-1"
    :aria-label="comment.isDeleted
      ? translate('Comments_CommentDeleted')
      : translate('Comments_CommentBy', comment.author.name)"
  >
    <span
      class="commentItem__avatar"
      :class="{ 'commentItem__avatar--deleted': comment.author.isDeleted || comment.isDeleted }"
      aria-hidden="true"
    >{{ comment.isDeleted ? '' : comment.author.initials }}</span>

    <div class="commentItem__body">
      <p
        v-if="comment.isDeleted"
        class="commentItem__deletedText"
      >{{ translate('Comments_CommentDeleted') }}</p>

      <template v-else>
        <div class="commentItem__meta">
          <span
            class="commentItem__author"
            :class="{ 'commentItem__author--deleted': comment.author.isDeleted }"
          >{{ comment.author.name }}</span>
          <time
            class="commentItem__time"
            :datetime="comment.createdAt"
            :title="comment.createdAtLabel"
          >{{ shownTime(comment.createdAt, comment.createdAtLabel) }}</time>
          <span
            v-if="comment.updatedAt"
            class="commentItem__edited"
            :title="translate('Comments_EditedAt', comment.updatedAtLabel || '')"
            tabindex="0"
          >{{ translate('Comments_Edited') }}</span>
        </div>

        <CommentComposer
          v-if="isEditing"
          ref="editor"
          class="commentItem__editor"
          mode="edit"
          :reference="reference"
          :initial-text="comment.text || ''"
          :initial-mentions="mentionedLogins"
          :allow-embeds="false"
          :aria-label="translate('Comments_EditCommentLabel')"
          :submit-label="translate('General_Save')"
          :autofocus="true"
          :submit="saveEdit"
          @cancel="cancelEdit"
        />
        <div
          v-else
          class="commentItem__content"
        ><template
          v-for="(part, index) in comment.contentParts"
          :key="index"
        ><a
          v-if="part.type === 'link'"
          class="commentItem__link"
          :href="part.url"
          target="_blank"
          rel="noopener noreferrer nofollow"
        >{{ part.text }}</a><span
          v-else-if="part.type === 'mention'"
          class="commentItem__mention"
        >{{ part.text }}</span><template v-else>{{ part.text }}</template></template></div>

        <div
          v-if="comment.embeds.length"
          class="commentItem__embeds"
        >
          <CommentEmbed
            v-for="embed in comment.embeds"
            :key="embed.index"
            :site-id="reference.siteId"
            :comment-id="comment.id"
            :index="embed.index"
            :type="embed.type"
          />
        </div>

        <div
          v-if="!isEditing"
          class="commentItem__actions"
        >
          <button
            v-if="comment.canReply"
            type="button"
            class="commentItem__iconButton commentItem__reply"
            :title="translate('Comments_Reply')"
            :aria-label="translate('Comments_ReplyTo', comment.author.name)"
            @click="$emit('reply', comment)"
          >
            <svg
              viewBox="0 0 24 24"
              width="18"
              height="18"
              aria-hidden="true"
              focusable="false"
            ><path
              d="M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5V20"
              fill="none"
              stroke="currentColor"
              stroke-width="1.8"
              stroke-linecap="round"
              stroke-linejoin="round"
            /></svg>
          </button>

          <div
            class="commentItem__reactions"
            role="group"
            :aria-label="translate('Comments_Reactions')"
          >
            <button
              v-for="reaction in comment.reactions"
              :key="reaction.code"
              type="button"
              class="commentItem__reaction"
              :class="{ 'commentItem__reaction--mine': reaction.reacted }"
              :aria-pressed="reaction.reacted ? 'true' : 'false'"
              :title="reactedBy(reaction)"
              :aria-label="reactionLabel(reaction)"
              :disabled="isReacting"
              @click="react(reaction.code)"
            >
              <span aria-hidden="true">{{ reaction.emoji }}</span>
              <span class="commentItem__reactionCount">{{ reaction.count }}</span>
            </button>
          </div>

          <div
            v-if="comment.canReact"
            ref="pickerPopup"
            class="commentItem__popup commentItem__reactionPicker"
            @keydown.esc.stop.prevent="closePicker(true)"
          >
            <button
              ref="pickerToggle"
              type="button"
              class="commentItem__iconButton commentItem__addReaction"
              :class="{ 'commentItem__iconButton--active': isPickerOpen }"
              :aria-label="translate('Comments_AddReaction')"
              :title="translate('Comments_AddReaction')"
              :aria-expanded="isPickerOpen ? 'true' : 'false'"
              :disabled="isReacting"
              @click="togglePicker"
            >
              <svg
                viewBox="0 0 24 24"
                width="18"
                height="18"
                aria-hidden="true"
                focusable="false"
              ><g
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
              ><path d="M21 12a9 9 0 1 1-8-8.95" /><path d="M8.5 14.5s1.3 1.8 3.5 1.8 3.5-1.8 3.5-1.8" /><path
                d="M9 9.5h.01M15 9.5h.01M18 2.5v5M15.5 5h5"
              /></g></svg>
            </button>
            <div
              v-if="isPickerOpen"
              class="commentItem__popupMenu commentItem__reactionMenu"
              role="group"
              :aria-label="translate('Comments_AddReaction')"
            >
              <button
                v-for="option in reactionOptions"
                :key="option.code"
                type="button"
                class="commentItem__reactionOption"
                :aria-label="reactionName(option.code)"
                :title="reactionName(option.code)"
                @click="react(option.code, true)"
              >{{ option.emoji }}</button>
            </div>
          </div>

          <button
            v-if="comment.canEdit"
            type="button"
            class="commentItem__iconButton commentItem__edit"
            :title="translate('General_Edit')"
            :aria-label="translate('Comments_EditCommentLabel')"
            @click="startEdit"
          ><span
            class="icon-edit"
            aria-hidden="true"
          /></button>

          <div
            v-if="comment.canDelete"
            ref="menuPopup"
            class="commentItem__popup commentItem__more"
            @keydown.esc.stop.prevent="closeMenu(true)"
          >
            <button
              ref="menuToggle"
              type="button"
              class="commentItem__iconButton commentItem__moreToggle"
              :class="{ 'commentItem__iconButton--active': isMenuOpen }"
              :title="translate('Comments_MoreActions')"
              :aria-label="translate('Comments_MoreActions')"
              aria-haspopup="menu"
              :aria-expanded="isMenuOpen ? 'true' : 'false'"
              @click="toggleMenu"
            ><span
              class="icon-more-horiz"
              aria-hidden="true"
            /></button>
            <ul
              v-if="isMenuOpen"
              class="commentItem__popupMenu commentItem__menu"
              role="menu"
            >
              <li role="none">
                <button
                  ref="deleteItem"
                  type="button"
                  role="menuitem"
                  class="commentItem__menuItem commentItem__delete"
                  @click="confirmDelete"
                ><span
                  class="icon-delete"
                  aria-hidden="true"
                /> {{ translate('General_Delete') }}</button>
              </li>
            </ul>
          </div>
        </div>
      </template>

      <div
        class="ui-confirm commentItem__confirm"
        ref="confirmDelete"
      >
        <h2>{{ translate('Comments_DeleteConfirm') }}</h2>
        <p>{{ translate('Comments_DeleteConfirmHelp') }}</p>
        <!-- Matomo's confirm dialog finds its buttons by these roles -->
        <!-- eslint-disable vuejs-accessibility/aria-role -->
        <input
          role="yes"
          type="button"
          :value="translate('General_Delete')"
        />
        <input
          role="no"
          type="button"
          :value="translate('General_Cancel')"
        />
        <!-- eslint-enable vuejs-accessibility/aria-role -->
      </div>

      <slot />
    </div>
  </article>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { Matomo, NotificationsStore, translate } from 'CoreHome';
import CommentComposer from '../CommentComposer/CommentComposer.vue';
import CommentEmbed from '../CommentEmbed/CommentEmbed.vue';
import {
  deleteComment,
  errorMessage,
  toggleReaction,
  updateComment,
} from '../api';
import { shownTime } from '../time';
import { Comment, Reaction, ThreadReference } from '../types';

// the reactions users can add, in display order (as on the server)
export const REACTIONS: { code: string, emoji: string }[] = [
  { code: 'thumbsup', emoji: '👍' },
  { code: 'heart', emoji: '❤️' },
  { code: 'smile', emoji: '😄' },
  { code: 'tada', emoji: '🎉' },
  { code: 'eyes', emoji: '👀' },
];

const REACTION_NAMES: Record<string, string> = {
  thumbsup: 'Comments_ReactionThumbsUp',
  heart: 'Comments_ReactionHeart',
  smile: 'Comments_ReactionSmile',
  tada: 'Comments_ReactionTada',
  eyes: 'Comments_ReactionEyes',
};

export interface ItemState {
  isEditing: boolean;
  isReacting: boolean;
  isPickerOpen: boolean;
  isMenuOpen: boolean;
}

/**
 * One comment or reply: author, time, text, attached reports, reactions, and the reply, edit and
 * delete actions.
 */
export default defineComponent({
  props: {
    comment: {
      type: Object as PropType<Comment>,
      required: true,
    },
    reference: {
      type: Object as PropType<ThreadReference>,
      required: true,
    },
    isReply: Boolean,
    isHighlighted: Boolean,
  },
  emits: ['reply', 'updated', 'deleted', 'reactions'],
  components: {
    CommentComposer,
    CommentEmbed,
  },
  data(): ItemState {
    return {
      isEditing: false,
      isReacting: false,
      isPickerOpen: false,
      isMenuOpen: false,
    };
  },
  mounted() {
    document.addEventListener('mousedown', this.onDocumentMousedown);
  },
  beforeUnmount() {
    document.removeEventListener('mousedown', this.onDocumentMousedown);
  },
  computed: {
    reactionOptions(): { code: string, emoji: string }[] {
      return REACTIONS;
    },
    mentionedLogins(): string[] {
      return this.comment.contentParts
        .filter((part) => part.type === 'mention' && part.login)
        .map((part) => part.login as string);
    },
  },
  methods: {
    translate,
    shownTime(iso: string, label: string): string {
      return shownTime(iso, label);
    },
    onDocumentMousedown(event: MouseEvent) {
      // a click elsewhere closes this comment's open menus (only its own: the replies inside it
      // have theirs)
      const target = event.target as Node;
      const picker = this.$refs.pickerPopup as HTMLElement|undefined;
      const menu = this.$refs.menuPopup as HTMLElement|undefined;
      if (this.isPickerOpen && (!picker || !picker.contains(target))) {
        this.isPickerOpen = false;
      }
      if (this.isMenuOpen && (!menu || !menu.contains(target))) {
        this.isMenuOpen = false;
      }
    },
    toggleMenu() {
      this.isMenuOpen = !this.isMenuOpen;
      if (this.isMenuOpen) {
        this.$nextTick(() => (this.$refs.deleteItem as HTMLElement|undefined)?.focus());
      }
    },
    closeMenu(refocus = false) {
      this.isMenuOpen = false;
      if (refocus) {
        this.$nextTick(() => (this.$refs.menuToggle as HTMLElement|undefined)?.focus());
      }
    },
    reactionName(code: string): string {
      return REACTION_NAMES[code] ? translate(REACTION_NAMES[code]) : code;
    },
    reactedBy(reaction: Reaction): string {
      // at most 10 names are sent, the others are counted
      if (reaction.others > 0) {
        return translate('Comments_ReactedByAndOthers', reaction.users.join(', '), `${reaction.others}`);
      }
      return translate('Comments_ReactedBy', reaction.users.join(', '));
    },
    reactionLabel(reaction: Reaction): string {
      return translate(
        'Comments_ReactionLabel',
        this.reactionName(reaction.code),
        `${reaction.count}`,
        reaction.others > 0
          ? translate('Comments_AndOthers', reaction.users.join(', '), `${reaction.others}`)
          : reaction.users.join(', '),
      );
    },
    focus() {
      (this.$refs.root as HTMLElement|undefined)?.focus({ preventScroll: false });
    },
    showError(error: unknown) {
      NotificationsStore.show({
        message: errorMessage(error),
        context: 'error',
        type: 'toast',
        id: 'commentsError',
      });
    },
    togglePicker() {
      this.isPickerOpen = !this.isPickerOpen;
    },
    closePicker(refocus = false) {
      this.isPickerOpen = false;
      if (refocus) {
        this.$nextTick(() => (this.$refs.pickerToggle as HTMLElement|undefined)?.focus());
      }
    },
    react(code: string, fromPicker = false) {
      this.isReacting = true;
      toggleReaction(this.reference.siteId, this.comment.id, code).then((result) => {
        this.$emit('reactions', this.comment.id, result.reactions);
      }).catch((error) => {
        this.showError(error);
      }).finally(() => {
        this.isReacting = false;
        if (fromPicker) {
          this.closePicker(true);
        }
      });
    },
    startEdit() {
      this.isEditing = true;
    },
    cancelEdit() {
      this.isEditing = false;
      this.$nextTick(() => this.focus());
    },
    saveEdit(text: string): Promise<void> {
      return updateComment(this.reference.siteId, this.comment.id, text).then((result) => {
        this.isEditing = false;
        this.$emit('updated', result.comment);
        this.$nextTick(() => this.focus());
      }).catch((error) => {
        this.showError(error);
        throw error;
      });
    },
    confirmDelete() {
      this.isMenuOpen = false;
      Matomo.helper.modalConfirm(this.$refs.confirmDelete as HTMLElement, {
        yes: () => {
          deleteComment(this.reference.siteId, this.comment.id).then(() => {
            this.$emit('deleted', this.comment.id);
          }).catch((error) => {
            this.showError(error);
          });
        },
      });
    },
  },
});
</script>
