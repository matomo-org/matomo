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
            :title="absolute(comment.createdAt)"
          >{{ relative(comment.createdAt) }}</time>
          <span
            v-if="comment.updatedAt"
            class="commentItem__edited"
            :title="translate('Comments_EditedAt', absolute(comment.updatedAt))"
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

        <div class="commentItem__actions">
          <button
            v-if="comment.canReply"
            type="button"
            class="commentItem__action commentItem__reply"
            @click="$emit('reply', comment)"
          >{{ translate('Comments_Reply') }}</button>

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
            <div
              v-if="comment.canReact"
              class="commentItem__reactionPicker"
              @keydown.esc.stop.prevent="closePicker(true)"
            >
              <button
                ref="pickerToggle"
                type="button"
                class="commentItem__action commentItem__addReaction"
                :aria-label="translate('Comments_AddReaction')"
                :title="translate('Comments_AddReaction')"
                :aria-expanded="isPickerOpen ? 'true' : 'false'"
                :disabled="isReacting"
                @click="togglePicker"
              ><span aria-hidden="true">☺︎+</span></button>
              <div
                v-if="isPickerOpen"
                class="commentItem__reactionMenu"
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
          </div>

          <span class="commentItem__spacer" />

          <button
            v-if="comment.canEdit && !isEditing"
            type="button"
            class="commentItem__action commentItem__edit"
            @click="startEdit"
          >{{ translate('General_Edit') }}</button>
          <button
            v-if="comment.canDelete"
            type="button"
            class="commentItem__action commentItem__delete"
            @click="confirmDelete"
          >{{ translate('General_Delete') }}</button>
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
import { absoluteTime, relativeTime } from '../time';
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
    };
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
    relative(iso: string): string {
      return relativeTime(iso);
    },
    absolute(iso: string): string {
      return absoluteTime(iso);
    },
    reactionName(code: string): string {
      return REACTION_NAMES[code] ? translate(REACTION_NAMES[code]) : code;
    },
    reactedBy(reaction: Reaction): string {
      return translate('Comments_ReactedBy', reaction.users.join(', '));
    },
    reactionLabel(reaction: Reaction): string {
      return translate(
        'Comments_ReactionLabel',
        this.reactionName(reaction.code),
        `${reaction.count}`,
        reaction.users.join(', '),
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
